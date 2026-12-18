<?php

declare(strict_types=1);

namespace T13Forms\Sitepackage\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use T13Forms\Sitepackage\Expression\ClientVariantsResolver;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Crypto\HashAlgo;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Exception\Crypto\InvalidHashStringException;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\RateLimiter\RateLimiterFactoryInterface;
use TYPO3\CMS\Core\Utility\ArrayUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Configuration\ConfigurationManagerInterface as ExtbaseConfigurationManagerInterface;
use TYPO3\CMS\Extbase\Mvc\ExtbaseRequestParameters;
use TYPO3\CMS\Extbase\Mvc\Request as ExtbaseRequest;
use TYPO3\CMS\Form\Domain\Factory\ArrayFormFactory;
use TYPO3\CMS\Form\Domain\Model\FormDefinition;
use TYPO3\CMS\Form\Domain\Model\FormElements\FileUpload;
use TYPO3\CMS\Form\Domain\Runtime\FormRuntime;
use TYPO3\CMS\Form\Domain\Runtime\FormState;
use TYPO3\CMS\Form\Mvc\Persistence\FormPersistenceManagerInterface;
use TYPO3\CMS\Form\Security\HashScope;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;

/**
 * Intercepts AJAX form submissions (detected via the X-Form-Ajax header)
 * and returns a JSON response with validation results and finisher outcomes
 * instead of rendering a full HTML page.
 *
 * Requests that also carry `X-Form-Validate: <field>,<field>` are
 * validate-only: the current page is validated and the errors of the
 * requested fields are returned as `{"fields": {...}, "form": [...]}`.
 * Nothing else happens: no page change, no new `__state`, no rendering,
 * no finishers. See handleValidateOnly().
 */
final class AjaxFormSubmitMiddleware implements MiddlewareInterface
{
    /**
     * Per-IP limit for validate-only requests. Override it with
     * $GLOBALS['TYPO3_CONF_VARS']['SYS']['rateLimiter']['sitepackage-form-validate'],
     * e.g. ['limit' => 300] or ['policy' => 'no_limit'].
     */
    private const VALIDATE_RATE_LIMIT = [
        'id' => 'sitepackage-form-validate',
        'policy' => 'sliding_window',
        'limit' => 120,
        'interval' => '1 minute',
    ];

    public function __construct(
        private readonly FormPersistenceManagerInterface $formPersistenceManager,
        private readonly HashService $hashService,
        private readonly ArrayFormFactory $formFactory,
        private readonly ExtbaseConfigurationManagerInterface $configurationManager,
        private readonly RateLimiterFactoryInterface $rateLimiterFactory,
        private readonly Context $context,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->isAjaxFormRequest($request)) {
            return $handler->handle($request);
        }

        // The RequestHandler at the end of the stack normally sets this global.
        // Since we short-circuit here, components like DefaultSanitizerBuilder
        // that rely on $GLOBALS['TYPO3_REQUEST'] would fail without this.
        $GLOBALS['TYPO3_REQUEST'] = $request;

        if ($request->hasHeader(ValidateOnlyFields::HEADER)) {
            return $this->handleValidateOnly($request);
        }

        try {
            return $this->handleAjaxSubmit($request);
        } catch (\Throwable $e) {
            return $this->submitError($e->getMessage(), 500);
        }
    }

    private function isAjaxFormRequest(ServerRequestInterface $request): bool
    {
        if ($request->getMethod() !== 'POST') {
            return false;
        }

        return $request->getHeaderLine('X-Form-Ajax') === '1';
    }

    private function handleAjaxSubmit(ServerRequestInterface $request): ResponseInterface
    {
        try {
            [$formArgs, $formIdentifier, $persistenceIdentifier] = $this->parseFormArguments($request);
        } catch (\InvalidArgumentException $e) {
            return $this->submitError($e->getMessage(), 400);
        }

        $extbaseRequest = $this->buildExtbaseRequest($request, $formArgs);
        $formRuntime = $this->buildFormDefinition($request, $extbaseRequest, $formIdentifier, $persistenceIdentifier)
            ->bind($extbaseRequest);

        $totalPages = count($formRuntime->getPages());
        $currentPage = $formRuntime->getCurrentPage();
        $isAfterLastPage = $currentPage === null;

        $rawErrors = $this->validationErrors($formRuntime);
        $errors = $this->withoutClientVariantsDisabled($rawErrors, $formRuntime);

        $newState = $this->serializeFormState($formRuntime);

        // The EventListener disables conditional elements before validation,
        // so normally isAfterLastPage is correct. As a safety net, if
        // processSubmittedFormValues() reset currentPage because of errors
        // that were ALL from disabled fields, we still treat the form as
        // finished when the submitted __currentPage indicates past-last-page.
        if (!$isAfterLastPage && $errors === [] && $rawErrors !== []) {
            $submittedPage = (int)($formArgs[$formIdentifier]['__currentPage'] ?? 0);
            if ($submittedPage >= $totalPages) {
                $isAfterLastPage = true;
            }
        }

        if ($isAfterLastPage && $errors === []) {
            return $this->handleFinishers($formRuntime, $totalPages, $newState);
        }

        $isValid = $errors === [];
        $currentPageIndex = $currentPage?->getIndex() ?? 0;

        return new JsonResponse([
            'valid' => $isValid,
            'errors' => $errors,
            'page' => ['current' => $currentPageIndex, 'total' => $totalPages],
            'finished' => false,
            'redirect' => null,
            'message' => null,
            'state' => $newState,
        ]);
    }

    /**
     * Validate-only request (`X-Form-Validate`), sent by FormLayer's server
     * validation while the visitor fills in the form.
     *
     * Validates the page the visitor is on (the last displayed page from
     * `__state`) exactly like a submit, then answers with the errors of the
     * requested fields only:
     *
     *   200 {"fields": {"email": ["…"], "name": []}, "form": []}
     *
     * It never advances the page, returns or changes `__state`, renders, or
     * runs finishers, so no mails are sent and nothing is saved. Uploaded
     * files are not mapped (that would store them), so file fields always
     * come back valid here and are checked on submit.
     *
     * 400 for malformed requests, 429 when the per-IP rate limit is hit.
     */
    private function handleValidateOnly(ServerRequestInterface $request): ResponseInterface
    {
        $limit = $this->rateLimiterFactory
            ->createRequestBasedLimiter($request, self::VALIDATE_RATE_LIMIT)
            ->consume();
        if (!$limit->isAccepted()) {
            return new JsonResponse(
                ['fields' => new \stdClass(), 'form' => ['Too many validation requests.']],
                429,
                ['Retry-After' => (string)max(1, $limit->getRetryAfter()->getTimestamp() - time())],
            );
        }

        try {
            $fields = ValidateOnlyFields::fromHeader($request->getHeaderLine(ValidateOnlyFields::HEADER));
            [$formArgs, $formIdentifier, $persistenceIdentifier] = $this->parseFormArguments($request);
            $lastDisplayedPageIndex = $this->lastDisplayedPageIndex($formArgs[$formIdentifier]['__state'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['fields' => new \stdClass(), 'form' => [$e->getMessage()]], 400);
        }

        // Validate the displayed page as if the visitor pressed "Next". The
        // browser sends no __currentPage without a pressed button, and a lower
        // value would make TYPO3 treat the request as "went back" and skip
        // validation.
        $formArgs[$formIdentifier]['__currentPage'] = (string)($lastDisplayedPageIndex + 1);

        try {
            $extbaseRequest = $this->buildExtbaseRequest($request, $formArgs);
            $formDefinition = $this->buildFormDefinition($request, $extbaseRequest, $formIdentifier, $persistenceIdentifier);
            $honeypot = $this->honeypotSnapshot($request, $formDefinition);
            try {
                $formRuntime = $formDefinition->bind($extbaseRequest);
            } finally {
                // bind() renders a new honeypot name into the session; keep the
                // one the visitor's page was rendered with.
                $this->restoreHoneypot($honeypot);
            }

            $errors = $this->withoutClientVariantsDisabled($this->validationErrors($formRuntime), $formRuntime);
            $form = array_values(array_merge($errors[''] ?? [], $errors['__form'] ?? []));
            foreach ($this->fileUploadIdentifiers($formRuntime) as $identifier) {
                unset($errors[$identifier]);
            }

            return new JsonResponse([
                'fields' => (object)ValidateOnlyFields::filterErrors($fields, $errors),
                'form' => $form,
            ]);
        } catch (\Throwable) {
            return new JsonResponse(['fields' => new \stdClass(), 'form' => []], 500);
        }
    }

    private function handleFinishers(
        FormRuntime $formRuntime,
        int $totalPages,
        string $state,
    ): ResponseInterface {
        try {
            $output = $formRuntime->render();

            return new JsonResponse([
                'valid' => true,
                'errors' => [],
                'page' => ['current' => $totalPages - 1, 'total' => $totalPages],
                'finished' => true,
                'redirect' => null,
                'message' => is_string($output) && $output !== '' ? $output : null,
                'state' => $state,
            ]);
        } catch (PropagateResponseException $e) {
            $response = $e->getResponse();
            $statusCode = $response->getStatusCode();

            if ($statusCode >= 300 && $statusCode < 400) {
                $redirectUrl = $response->getHeaderLine('Location');
                return new JsonResponse([
                    'valid' => true,
                    'errors' => [],
                    'page' => ['current' => $totalPages - 1, 'total' => $totalPages],
                    'finished' => true,
                    'redirect' => $redirectUrl,
                    'message' => null,
                    'state' => $state,
                ]);
            }

            throw $e;
        }
    }

    private function submitError(string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'valid' => false,
            'errors' => ['__global' => [$message]],
            'page' => ['current' => 0, 'total' => 1],
            'finished' => false,
            'redirect' => null,
            'message' => null,
            'state' => '',
        ], $status);
    }

    /**
     * @return array{0: array<string, mixed>, 1: string, 2: string} Form arguments, form identifier, persistence identifier
     * @throws \InvalidArgumentException for malformed requests
     */
    private function parseFormArguments(ServerRequestInterface $request): array
    {
        $parsedBody = $request->getParsedBody();
        $formArgs = is_array($parsedBody) ? ($parsedBody['tx_form_formframework'] ?? []) : [];
        if (!is_array($formArgs) || $formArgs === []) {
            throw new \InvalidArgumentException('No form data received.', 1766000010);
        }

        $formIdentifier = $this->extractFormIdentifier($formArgs);
        if ($formIdentifier === null) {
            throw new \InvalidArgumentException('Could not determine form identifier.', 1766000011);
        }

        $persistenceIdentifier = $formArgs[$formIdentifier]['__persistenceIdentifier'] ?? '';
        if (!is_string($persistenceIdentifier) || $persistenceIdentifier === '') {
            throw new \InvalidArgumentException('Missing persistence identifier.', 1766000012);
        }

        return [$formArgs, $formIdentifier, $persistenceIdentifier];
    }

    /**
     * Loads the form definition and builds it for the submitted form identifier.
     */
    private function buildFormDefinition(
        ServerRequestInterface $request,
        ExtbaseRequest $extbaseRequest,
        string $formIdentifier,
        string $persistenceIdentifier,
    ): FormDefinition {
        $this->configurationManager->setRequest($request);
        $typoScriptSettings = $this->configurationManager->getConfiguration(
            ExtbaseConfigurationManagerInterface::CONFIGURATION_TYPE_SETTINGS,
            'form',
        );

        $formDefinition = $this->formPersistenceManager->load(
            $persistenceIdentifier,
            $typoScriptSettings,
            $request,
        );
        $formDefinition['persistenceIdentifier'] = $persistenceIdentifier;
        $formDefinition = ArrayUtility::setValueByPath(
            $formDefinition,
            'renderingOptions._originalIdentifier',
            $formDefinition['identifier'],
            '.',
        );

        // The submitted form identifier already includes the content element
        // UID suffix (e.g. "contact-5"). Override the loaded definition's
        // identifier to match so FormRuntime can find its submitted data.
        $formDefinition['identifier'] = $formIdentifier;

        $prototypeName = $formDefinition['prototypeName'] ?? 'standard';

        return $this->formFactory->build($formDefinition, $prototypeName, $extbaseRequest);
    }

    /**
     * Reads the last displayed page from the submitted `__state`.
     *
     * @throws \InvalidArgumentException when the state is missing or its HMAC is invalid
     */
    private function lastDisplayedPageIndex(mixed $serializedStateWithHmac): int
    {
        if (!is_string($serializedStateWithHmac) || $serializedStateWithHmac === '') {
            throw new \InvalidArgumentException('Missing form state.', 1766000013);
        }

        try {
            $serializedState = $this->hashService->validateAndStripHmac(
                $serializedStateWithHmac,
                HashScope::FormState->prefix(),
                HashAlgo::SHA3_256,
            );
        } catch (InvalidHashStringException) {
            throw new \InvalidArgumentException('Invalid form state.', 1766000014);
        }

        $formState = unserialize(base64_decode($serializedState), ['allowed_classes' => [FormState::class]]);
        if (!$formState instanceof FormState || !$formState->isFormSubmitted()) {
            throw new \InvalidArgumentException('Invalid form state.', 1766000015);
        }

        return $formState->getLastDisplayedPageIndex();
    }

    /**
     * Finds the form identifier key from the submitted arguments.
     * The form data is nested as tx_form_formframework[formId][...].
     */
    private function extractFormIdentifier(array $formArgs): ?string
    {
        foreach ($formArgs as $key => $value) {
            if (is_array($value)) {
                return (string) $key;
            }
        }
        return null;
    }

    private function buildExtbaseRequest(
        ServerRequestInterface $request,
        array $formArgs,
    ): ExtbaseRequest {
        $extbaseParameters = new ExtbaseRequestParameters();
        $extbaseParameters->setPluginName('Formframework');
        $extbaseParameters->setControllerExtensionName('Form');

        // FormRuntime::isRenderedCached() checks the currentContentObject
        // attribute to decide if it may process submitted values. Without a
        // content object it assumes cached context and ignores POST data.
        // Provide a USER_INT content object so the runtime treats this as
        // an uncached, processable submission.
        $contentObject = GeneralUtility::makeInstance(ContentObjectRenderer::class);
        $contentObject->setUserObjectType(ContentObjectRenderer::OBJECTTYPE_USER_INT);

        $psrRequest = $request
            ->withAttribute('extbase', $extbaseParameters)
            ->withAttribute('currentContentObject', $contentObject);
        $extbaseRequest = new ExtbaseRequest($psrRequest);
        $extbaseRequest = $extbaseRequest->withArguments($formArgs);

        return $extbaseRequest;
    }

    /**
     * Validation errors of the bound runtime as element identifier => messages.
     *
     * @return array<string, list<string>>
     */
    private function validationErrors(FormRuntime $formRuntime): array
    {
        /** @var ExtbaseRequestParameters $extbaseParams */
        $extbaseParams = $formRuntime->getRequest()->getAttribute('extbase');

        return $this->flattenErrors($extbaseParams->getOriginalRequestMappingResults(), $formRuntime->getIdentifier());
    }

    /**
     * Extracts errors from the validation Result into a flat
     * Record<fieldIdentifier, string[]> structure.
     */
    private function flattenErrors(
        \TYPO3\CMS\Extbase\Error\Result $result,
        string $formIdentifier,
    ): array {
        $flattenedErrors = $result->getFlattenedErrors();
        $errors = [];

        foreach ($flattenedErrors as $propertyPath => $errorList) {
            $fieldName = $propertyPath;
            $prefix = $formIdentifier . '.';
            if (str_starts_with($fieldName, $prefix)) {
                $fieldName = substr($fieldName, strlen($prefix));
            } elseif ($fieldName === $formIdentifier) {
                $fieldName = '__form';
            }

            $messages = [];
            foreach ($errorList as $error) {
                $messages[] = $error->getMessage();
            }

            if ($messages !== []) {
                $errors[$fieldName] = $messages;
            }
        }

        return $errors;
    }

    /**
     * @param array<string, list<string>> $errors
     * @return array<string, list<string>>
     */
    private function withoutClientVariantsDisabled(array $errors, FormRuntime $formRuntime): array
    {
        if ($errors === [] || $formRuntime->getFormState() === null) {
            return $errors;
        }

        $disabled = (new ClientVariantsResolver())->disabledIdentifiers($formRuntime);

        return array_diff_key($errors, array_flip($disabled));
    }

    /**
     * @return list<string>
     */
    private function fileUploadIdentifiers(FormRuntime $formRuntime): array
    {
        $identifiers = [];
        foreach ($formRuntime->getFormDefinition()->getPages() as $page) {
            foreach ($page->getElementsRecursively() as $element) {
                if ($element instanceof FileUpload) {
                    $identifiers[] = $element->getIdentifier();
                }
            }
        }
        return $identifiers;
    }

    /**
     * The honeypot field names stored in the visitor's session for each page.
     *
     * @return array{user: FrontendUserAuthentication, type: string, values: array<string, mixed>}|null
     */
    private function honeypotSnapshot(ServerRequestInterface $request, FormDefinition $formDefinition): ?array
    {
        $honeypot = $formDefinition->getRenderingOptions()['honeypot'] ?? [];
        $frontendUser = $request->getAttribute('frontend.user');
        if (!is_array($honeypot) || ($honeypot['enable'] ?? false) === false || !$frontendUser instanceof FrontendUserAuthentication) {
            return null;
        }

        // FormRuntime keeps the name in the user data when logged in, else in the session.
        $type = $this->context->getPropertyFromAspect('frontend.user', 'isLoggedIn', false) ? 'user' : 'ses';
        $values = [];
        foreach ($formDefinition->getPages() as $page) {
            $key = FormRuntime::HONEYPOT_NAME_SESSION_IDENTIFIER . $formDefinition->getIdentifier() . $page->getIdentifier();
            $values[$key] = $frontendUser->getKey($type, $key);
        }

        return ['user' => $frontendUser, 'type' => $type, 'values' => $values];
    }

    /**
     * @param array{user: FrontendUserAuthentication, type: string, values: array<string, mixed>}|null $snapshot
     */
    private function restoreHoneypot(?array $snapshot): void
    {
        if ($snapshot === null) {
            return;
        }
        foreach ($snapshot['values'] as $key => $value) {
            if ($snapshot['user']->getKey($snapshot['type'], $key) !== $value) {
                $snapshot['user']->setKey($snapshot['type'], $key, $value);
            }
        }
    }

    private function serializeFormState(FormRuntime $formRuntime): string
    {
        $formState = $formRuntime->getFormState();
        if ($formState === null) {
            return '';
        }

        return $this->hashService->appendHmac(
            base64_encode(serialize($formState)),
            HashScope::FormState->prefix(),
            HashAlgo::SHA3_256,
        );
    }
}

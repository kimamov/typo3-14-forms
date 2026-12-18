<?php

declare(strict_types=1);

namespace T13Forms\Sitepackage\EventListener;

use T13Forms\Sitepackage\Expression\ClientVariantsResolver;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Form\Domain\Model\Renderable\AbstractRenderable;
use TYPO3\CMS\Form\Event\AfterCurrentPageIsResolvedEvent;

/**
 * Disables form elements whose clientVariants conditions are not met,
 * so TYPO3's FormRuntime skips their validation in mapAndValidatePage().
 *
 * Fires after form state is initialized (submitted values available) but
 * before processSubmittedFormValues() runs validation.
 *
 * See ClientVariantsResolver for the rules (containers, hidden means empty).
 */
#[AsEventListener('t13forms/client-variants-validation')]
final class ClientVariantsValidationListener
{
    private readonly ClientVariantsResolver $resolver;

    public function __construct()
    {
        $this->resolver = new ClientVariantsResolver();
    }

    public function __invoke(AfterCurrentPageIsResolvedEvent $event): void
    {
        $formRuntime = $event->formRuntime;
        $formState = $formRuntime->getFormState();

        if ($formState === null || !$formState->isFormSubmitted()) {
            return;
        }

        $disabled = array_flip($this->resolver->disabledIdentifiers($formRuntime));
        if ($disabled === []) {
            return;
        }

        foreach ($formRuntime->getFormDefinition()->getPages() as $page) {
            foreach ($page->getElementsRecursively() as $element) {
                // Disabling a container is enough for TYPO3 to skip the elements
                // inside it; they are disabled too so other code sees it directly.
                if (isset($disabled[$element->getIdentifier()]) && $element instanceof AbstractRenderable) {
                    $element->setRenderingOption('enabled', false);
                }
            }
        }
    }
}

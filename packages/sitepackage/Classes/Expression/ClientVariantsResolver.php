<?php

declare(strict_types=1);

namespace T13Forms\Sitepackage\Expression;

use TYPO3\CMS\Form\Domain\Model\FormElements\FormElementInterface;
use TYPO3\CMS\Form\Domain\Model\Renderable\CompositeRenderableInterface;
use TYPO3\CMS\Form\Domain\Runtime\FormRuntime;

/**
 * Decides which form elements are hidden by their clientVariants conditions,
 * the same way the frontend client-variants plugin does:
 *
 * - An element is enabled when one of its variants with `enabled: true`
 *   matches; otherwise it is disabled.
 * - A disabled container (section, fieldset, grid row) disables every element
 *   inside it.
 * - Disabled elements count as empty ('') in other conditions. Conditions are
 *   evaluated again until the set of disabled elements stops changing, so
 *   chains of conditions settle the same way on both sides. A cycle is cut off
 *   after as many rounds as there are conditions.
 */
final class ClientVariantsResolver
{
    private readonly ClientVariantsEvaluator $evaluator;

    public function __construct(?ClientVariantsEvaluator $evaluator = null)
    {
        $this->evaluator = $evaluator ?? new ClientVariantsEvaluator();
    }

    /**
     * Identifiers of all elements disabled by clientVariants, including the
     * elements inside disabled containers.
     *
     * Values come from the current request, falling back to the form state,
     * because the form state is only filled after validation.
     *
     * @return list<string>
     */
    public function disabledIdentifiers(FormRuntime $formRuntime): array
    {
        $formState = $formRuntime->getFormState();
        $requestArgs = $formRuntime->getRequest()->getArguments();

        $values = [];
        $variants = [];
        $descendants = [];

        foreach ($formRuntime->getFormDefinition()->getPages() as $page) {
            foreach ($page->getElementsRecursively() as $element) {
                $id = $element->getIdentifier();
                $values[$id] = self::stringify($requestArgs[$id] ?? $formState?->getFormValue($id));

                if (!$element instanceof FormElementInterface) {
                    continue;
                }
                $elementVariants = $element->getProperties()['clientVariants'] ?? null;
                if (!is_array($elementVariants) || $elementVariants === []) {
                    continue;
                }
                $variants[$id] = $elementVariants;
                if ($element instanceof CompositeRenderableInterface) {
                    $descendants[$id] = array_map(
                        static fn($child): string => $child->getIdentifier(),
                        array_values($element->getRenderablesRecursively()),
                    );
                }
            }
        }

        return $this->resolve($values, $variants, $descendants);
    }

    /**
     * The settle loop, independent of TYPO3's object model.
     *
     * @param array<string, string> $values Element identifier => submitted value
     * @param array<string, array<int, array{condition?: string, enabled?: bool}>> $variants Element identifier => its clientVariants
     * @param array<string, list<string>> $descendants Container identifier => identifiers of every element inside it
     * @return list<string> Disabled identifiers
     */
    public function resolve(array $values, array $variants, array $descendants = []): array
    {
        $disabled = [];
        $maxRounds = count($variants) + 1;

        for ($round = 0; $round <= $maxRounds; $round++) {
            $resolved = $values;
            foreach ($disabled as $id => $_) {
                $resolved[$id] = '';
            }

            $next = [];
            foreach ($variants as $id => $elementVariants) {
                if ($this->matches($elementVariants, $resolved)) {
                    continue;
                }
                $next[$id] = true;
                foreach ($descendants[$id] ?? [] as $childId) {
                    $next[$childId] = true;
                }
            }

            $settled = count($next) === count($disabled) && array_diff_key($next, $disabled) === [];
            $disabled = $next;
            if ($settled) {
                break;
            }
        }

        return array_map('strval', array_keys($disabled));
    }

    /**
     * @param array<int, array{condition?: string, enabled?: bool}> $variants
     * @param array<string, string> $values
     */
    private function matches(array $variants, array $values): bool
    {
        foreach ($variants as $variant) {
            $condition = $variant['condition'] ?? '';
            if (!is_string($condition) || $condition === '' || ($variant['enabled'] ?? false) !== true) {
                continue;
            }
            if ($this->evaluator->evaluate($condition, $values)) {
                return true;
            }
        }
        return false;
    }

    private static function stringify(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_array($value)) {
            return is_string($value['date'] ?? null)
                ? $value['date']
                : implode(' ', array_filter($value, 'is_string'));
        }
        if (is_scalar($value)) {
            return (string)$value;
        }
        return '';
    }
}

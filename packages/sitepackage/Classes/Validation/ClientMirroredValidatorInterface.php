<?php

declare(strict_types=1);

namespace T13Forms\Sitepackage\Validation;

/**
 * Implement this on a custom PHP validator that also has a FormLayer client
 * validator (registered with `registerValidator()` in TypeScript).
 *
 * `sitepackage:form.validationData` then emits it as a normal client rule.
 * Custom validators without this interface are emitted with `"server": true`:
 * the browser skips them and leaves them to server validation
 * (`data-server-validation="client+server"`) and to the submit.
 */
interface ClientMirroredValidatorInterface
{
    /**
     * The `type` of the matching FormLayer client validator.
     */
    public static function getClientValidatorType(): string;
}

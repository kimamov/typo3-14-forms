<?php

declare(strict_types=1);

namespace T13Forms\Sitepackage\Middleware;

/**
 * Parses the `X-Form-Validate: <field>,<field>` header of a validate-only
 * request into a list of field names.
 */
final class ValidateOnlyFields
{
    public const HEADER = 'X-Form-Validate';
    public const MAX_FIELDS = 100;

    /**
     * Element identifiers or full names such as `tx_form_formframework[contact][email]`.
     */
    private const NAME_PATTERN = '/^[A-Za-z0-9_.\-\[\]]{1,200}$/';

    /**
     * @return list<string>
     * @throws \InvalidArgumentException when the header is empty or malformed
     */
    public static function fromHeader(string $header): array
    {
        $names = [];
        foreach (explode(',', $header) as $name) {
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                throw new \InvalidArgumentException('Invalid field name in ' . self::HEADER . '.', 1766000001);
            }
            $names[$name] = $name;
        }

        if ($names === []) {
            throw new \InvalidArgumentException(self::HEADER . ' names no fields.', 1766000002);
        }
        if (count($names) > self::MAX_FIELDS) {
            throw new \InvalidArgumentException(self::HEADER . ' names too many fields.', 1766000003);
        }

        return array_values($names);
    }

    /**
     * The element identifier a requested name refers to:
     * `tx_form_formframework[contact][email]` → `email`,
     * `participants[1][email]` → `participants.1.email`.
     */
    public static function toIdentifier(string $name): string
    {
        if (preg_match('/^tx_form_formframework\[[^\]]*\](\[.+)$/', $name, $prefixed) === 1) {
            preg_match_all('/\[([^\]]*)\]/', $prefixed[1], $segments);
            return implode('.', $segments[1]);
        }
        $bracket = strpos($name, '[');
        if ($bracket === false) {
            return $name;
        }
        preg_match_all('/\[([^\]]*)\]/', substr($name, $bracket), $segments);
        return implode('.', [substr($name, 0, $bracket), ...$segments[1]]);
    }

    /**
     * Keep only the errors of the requested fields, keyed by the requested
     * names. A requested field without errors maps to `[]` (valid).
     *
     * @param list<string> $requested
     * @param array<string, list<string>> $errors Element identifier => messages
     * @return array<string, list<string>>
     */
    public static function filterErrors(array $requested, array $errors): array
    {
        $fields = [];
        foreach ($requested as $name) {
            $fields[$name] = array_values($errors[self::toIdentifier($name)] ?? []);
        }
        return $fields;
    }
}

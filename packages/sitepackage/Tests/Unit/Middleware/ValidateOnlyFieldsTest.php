<?php

declare(strict_types=1);

namespace T13Forms\Sitepackage\Tests\Unit\Middleware;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use T13Forms\Sitepackage\Middleware\ValidateOnlyFields;

final class ValidateOnlyFieldsTest extends TestCase
{
    #[Test]
    public function parsesTrimsAndDeduplicatesNames(): void
    {
        self::assertSame(
            ['email', 'name', 'tx_form_formframework[contact-1][email]'],
            ValidateOnlyFields::fromHeader(' email, name,,email , tx_form_formframework[contact-1][email]'),
        );
    }

    public static function malformedHeaders(): array
    {
        return [
            'empty' => [''],
            'only separators' => [' , ,'],
            'space inside a name' => ['first name'],
            'quote' => ['email"'],
            'too long' => [str_repeat('a', 201)],
            'too many' => [implode(',', array_map(static fn(int $i): string => 'f' . $i, range(1, 101)))],
        ];
    }

    #[Test]
    #[DataProvider('malformedHeaders')]
    public function rejectsMalformedHeaders(string $header): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ValidateOnlyFields::fromHeader($header);
    }

    #[Test]
    public function mapsNamesToElementIdentifiers(): void
    {
        self::assertSame('email', ValidateOnlyFields::toIdentifier('email'));
        self::assertSame('email', ValidateOnlyFields::toIdentifier('tx_form_formframework[contact-1][email]'));
        self::assertSame('participants.1.email', ValidateOnlyFields::toIdentifier('tx_form_formframework[contact-1][participants][1][email]'));
        self::assertSame('participants.1.email', ValidateOnlyFields::toIdentifier('participants[1][email]'));
        self::assertSame('participants.1.email', ValidateOnlyFields::toIdentifier('participants.1.email'));
    }

    #[Test]
    public function keepsOnlyRequestedFieldsUnderTheirRequestedNames(): void
    {
        $errors = [
            'email' => ['Already registered.'],
            'name' => ['Required.'],
            'Xy12ab' => ['Honeypot.'],
        ];

        self::assertSame(
            [
                'tx_form_formframework[contact-1][email]' => ['Already registered.'],
                'phone' => [],
            ],
            ValidateOnlyFields::filterErrors(['tx_form_formframework[contact-1][email]', 'phone'], $errors),
        );
    }
}

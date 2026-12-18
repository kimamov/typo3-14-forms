<?php

declare(strict_types=1);

namespace T13Forms\Sitepackage\Tests\Unit\Expression;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use T13Forms\Sitepackage\Expression\ClientVariantsResolver;

final class ClientVariantsResolverTest extends TestCase
{
    private static function when(string $condition, bool $enabled = true): array
    {
        return [['condition' => $condition, 'enabled' => $enabled]];
    }

    #[Test]
    public function disablesElementsWhoseConditionFails(): void
    {
        $disabled = (new ClientVariantsResolver())->resolve(
            ['country' => 'at', 'taxId' => 'x', 'vatId' => 'y'],
            [
                'taxId' => self::when('formValue("country") == "de"'),
                'vatId' => self::when('formValue("country") in ["de", "at"]'),
            ],
        );

        self::assertSame(['taxId'], $disabled);
    }

    #[Test]
    public function variantsWithoutEnabledTrueNeverEnable(): void
    {
        $disabled = (new ClientVariantsResolver())->resolve(
            ['country' => 'de'],
            ['taxId' => self::when('formValue("country") == "de"', false)],
        );

        self::assertSame(['taxId'], $disabled);
    }

    #[Test]
    public function disabledContainerDisablesEverythingInside(): void
    {
        $disabled = (new ClientVariantsResolver())->resolve(
            ['company' => '', 'vat' => 'DE1', 'street' => 'Main St'],
            ['billing' => self::when('formValue("company") != ""')],
            ['billing' => ['vat', 'street']],
        );

        self::assertSame(['billing', 'vat', 'street'], $disabled);
    }

    #[Test]
    public function hiddenElementsCountAsEmptyInOtherConditions(): void
    {
        // vat keeps a stale value, but is hidden with its container,
        // so vatNote (shown only when vat is filled) is hidden too.
        $disabled = (new ClientVariantsResolver())->resolve(
            ['company' => '', 'vat' => 'DE1', 'vatNote' => ''],
            [
                'vatNote' => self::when('formValue("vat") != ""'),
                'billing' => self::when('formValue("company") != ""'),
            ],
            ['billing' => ['vat']],
        );

        sort($disabled);
        self::assertSame(['billing', 'vat', 'vatNote'], $disabled);
    }

    #[Test]
    public function chainsSettleRegardlessOfOrder(): void
    {
        // c depends on b, b on a; a is hidden.
        $disabled = (new ClientVariantsResolver())->resolve(
            ['toggle' => 'no', 'a' => '1', 'b' => '1', 'c' => '1'],
            [
                'c' => self::when('formValue("b") != ""'),
                'b' => self::when('formValue("a") != ""'),
                'a' => self::when('formValue("toggle") == "yes"'),
            ],
        );

        sort($disabled);
        self::assertSame(['a', 'b', 'c'], $disabled);
    }

    #[Test]
    public function circularConditionsStop(): void
    {
        // x is shown when y is empty, y when x is empty: never settles.
        $disabled = (new ClientVariantsResolver())->resolve(
            ['x' => '1', 'y' => '1'],
            [
                'x' => self::when('formValue("y") == ""'),
                'y' => self::when('formValue("x") == ""'),
            ],
        );

        self::assertIsArray($disabled);
    }

    #[Test]
    public function acceptsJavaScriptStyleOperators(): void
    {
        $disabled = (new ClientVariantsResolver())->resolve(
            ['country' => 'de', 'newsletter' => ''],
            ['taxId' => self::when('formValue("country") === "de" && formValue("newsletter") !== "1"')],
        );

        self::assertSame([], $disabled);
    }
}

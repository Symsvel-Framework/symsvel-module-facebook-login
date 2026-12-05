<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class PublicCatalogueMetadataTest extends TestCase
{
    public function testPublicMetadataIsBilingualAndScopeCompatible(): void
    {
        $package = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $catalogue = $package['extra']['symsvel-module']['catalogue'];
        self::assertSame(1, $catalogue['schema']);
        self::assertSame(['app'], $catalogue['requiresAny']);
        foreach (['name', 'description'] as $field) {
            self::assertSame(['en', 'fr'], array_keys($catalogue[$field]));
            foreach ($catalogue[$field] as $value) {
                self::assertIsString($value);
                self::assertNotSame('', trim($value));
            }
        }
    }
}

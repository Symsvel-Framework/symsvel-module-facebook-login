<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SymSvel\Module\FacebookLogin\FacebookLoginBundle;

final class FacebookLoginBundleTest extends TestCase
{
    public function testBundleCanBeInstantiated(): void
    {
        self::assertInstanceOf(FacebookLoginBundle::class, new FacebookLoginBundle());
    }
}

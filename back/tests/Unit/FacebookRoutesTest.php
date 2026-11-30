<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\FacebookLogin\FacebookLoginBundle;
use SymSvel\Module\FacebookLogin\Controller\FacebookLoginController;
use SymSvel\Module\FacebookLogin\Controller\FacebookProfileController;
use SymSvel\Module\FacebookLogin\Controller\FacebookNotificationController;

final class FacebookRoutesTest extends TestCase
{
    public function testDraftRecipeAndControllerAttributesAgree(): void
    {
        $root = dirname(__DIR__, 3);
        $recipe = json_decode((string) file_get_contents($root.'/recipe/recipe.json'), true, 32, JSON_THROW_ON_ERROR);
        $package = $recipe['manifests']['symsvel-framework/module-facebook-login'];
        self::assertSame(['all'], $package['manifest']['bundles'][FacebookLoginBundle::class]);
        self::assertSame('REPLACE_WITH_RECIPE_COMMIT_SHA', $package['ref']);
        self::assertSame([
            'facebook-login:', '    resource:',
            "        path: '../../vendor/symsvel-framework/module-facebook-login/back/src/Controller/'",
            '        namespace: SymSvel\Module\FacebookLogin\Controller', '    type: attribute', '',
        ], $package['files']['config/routes/facebook-login.yaml']['contents']);
        $actual = [];
        foreach ([FacebookLoginController::class, FacebookProfileController::class, FacebookNotificationController::class] as $class) {
            foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                foreach ($method->getAttributes(Route::class) as $attribute) {
                    $route = $attribute->newInstance();
                    self::assertSame($route->name === 'symsvel_facebook_deletion_status' ? ['GET'] : ['POST'], $route->methods);
                    self::assertArrayNotHasKey($route->name, $actual);
                    $actual[$route->name] = $route->path;
                }
            }
        }
        ksort($actual);
        self::assertSame([
            'symsvel_facebook_data_deletion' => '/apiopen/facebook-login/data-deletion',
            'symsvel_facebook_deauthorize' => '/apiopen/facebook-login/deauthorize',
            'symsvel_facebook_deletion_status' => '/apiopen/facebook-login/deletion-status',
            'symsvel_facebook_login_start' => '/apiopen/facebook-login/start',
            'symsvel_facebook_login_status' => '/apiopen/facebook-login/status',
            'symsvel_facebook_profile_complete' => '/api/facebook-login/profile/complete',
            'symsvel_facebook_profile_start' => '/api/facebook-login/profile/start',
            'symsvel_facebook_profile_status' => '/api/facebook-login/profile/status',
            'symsvel_facebook_profile_unlink' => '/api/facebook-login/profile/unlink',
        ], $actual);
    }
}

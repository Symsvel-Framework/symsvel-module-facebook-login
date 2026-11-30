<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use SymSvel\Module\FacebookLogin\OAuth\FacebookOAuthClient;
use SymSvel\Module\FacebookLogin\Maintenance\FacebookCleanup;
use SymSvel\Module\FacebookLogin\Command\CleanupFacebookLoginCommand;
use SymSvel\Module\FacebookLogin\Callback\FacebookCallbackReceipts;
use SymSvel\Module\FacebookLogin\Callback\FacebookRevocationFence;
use SymSvel\Module\FacebookLogin\Callback\FacebookNotificationProcessor;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAttemptStore;
use SymSvel\Module\FacebookLogin\Authorization\FacebookAuthorizationFlow;
use SymSvel\Module\FacebookLogin\Identity\FacebookIdentityStore;
use SymSvel\Module\FacebookLogin\Identity\FacebookProfile;
use SymSvel\Module\FacebookLogin\Controller\FacebookLoginController;
use SymSvel\Module\FacebookLogin\Controller\FacebookProfileController;
use SymSvel\Module\FacebookLogin\Controller\FacebookNotificationController;
use SymSvel\Module\FacebookLogin\Callback\FacebookReceiptOrigin;
use SymSvel\Module\FacebookLogin\Identity\FacebookExternalProvider;
use SymSvel\Module\FacebookLogin\Identity\FacebookSecurityContributor;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSettingProvider;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSettings;

final class FacebookLoginBundle extends AbstractBundle
{
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->register(FacebookLoginSettingProvider::class)->addTag('symsvel.settings.definition_provider');
        $builder->register(FacebookLoginSettings::class)->setAutowired(true)->setPublic(false);

        $builder->register(FacebookAttemptStore::class)->setAutowired(true)
            ->setArgument('$db', new Reference('doctrine.dbal.default_connection'))
            ->setArgument('$secret', '%kernel.secret%');
        $builder->register(FacebookAuthorizationFlow::class)->setAutowired(true);
        foreach ([FacebookIdentityStore::class, FacebookExternalProvider::class, FacebookSecurityContributor::class] as $service) {
            $builder->register($service)->setAutowired(true)
                ->setArgument('$db', new Reference('doctrine.dbal.default_connection'));
        }
        $builder->getDefinition(FacebookExternalProvider::class)->addTag('symsvel.auth.external_app_identity_provider');
        $builder->getDefinition(FacebookSecurityContributor::class)->addTag('symsvel.auth.app_principal_security_contributor');

        $builder->register(FacebookProfile::class)->setAutowired(true)->setPublic(false);

        $builder->register(FacebookLoginController::class)->setAutowired(true)->addTag('controller.service_arguments');
        $builder->register(FacebookProfileController::class)->setAutowired(true)->addTag('controller.service_arguments');

        $builder->register(FacebookCallbackReceipts::class)->setAutowired(true)
            ->setArgument('$db', new Reference('doctrine.dbal.default_connection'))
            ->setArgument('$secret', '%kernel.secret%');
        foreach ([FacebookRevocationFence::class, FacebookNotificationProcessor::class] as $service) {
            $builder->register($service)->setAutowired(true)
                ->setArgument('$db', new Reference('doctrine.dbal.default_connection'));
        }

        $builder->register(FacebookReceiptOrigin::class)->setAutowired(true);
        $builder->register(FacebookNotificationController::class)->setAutowired(true)->addTag('controller.service_arguments');

        $builder->register(FacebookCleanup::class)->setAutowired(true)->setPublic(false);
        $builder->register(CleanupFacebookLoginCommand::class)->setAutowired(true)->addTag('console.command');

        // Do not autowire the shared Symfony HTTP client: it may expose OAuth credentials.
        $builder->register(FacebookOAuthClient::class)
            ->setFactory([FacebookOAuthClient::class, 'create'])
            ->setAutowired(false)
            ->setPublic(false);
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->extension('framework', ['translator' => ['paths' => [dirname(__DIR__).'/translations']]]);
    }
}

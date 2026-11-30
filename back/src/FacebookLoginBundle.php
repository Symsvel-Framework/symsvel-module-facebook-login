<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use SymSvel\Module\FacebookLogin\OAuth\FacebookOAuthClient;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSettingProvider;
use SymSvel\Module\FacebookLogin\Settings\FacebookLoginSettings;

final class FacebookLoginBundle extends AbstractBundle
{
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->register(FacebookLoginSettingProvider::class)->addTag('symsvel.settings.definition_provider');
        $builder->register(FacebookLoginSettings::class)->setAutowired(true)->setPublic(false);

        // Do not autowire the shared Symfony HTTP client: it may expose OAuth credentials.
        $builder->register(FacebookOAuthClient::class)
            ->setFactory([FacebookOAuthClient::class, 'create'])
            ->setAutowired(false)
            ->setPublic(false);
    }
}

<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use SymSvel\Module\FacebookLogin\OAuth\FacebookOAuthClient;

final class FacebookLoginBundle extends AbstractBundle
{
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        // Do not autowire the shared Symfony HTTP client: it may expose OAuth credentials.
        $builder->register(FacebookOAuthClient::class)
            ->setFactory([FacebookOAuthClient::class, 'create'])
            ->setAutowired(false)
            ->setPublic(false);
    }
}

<?php

declare(strict_types=1);

namespace SymSvel\Module\FacebookLogin\Settings;

use SymSvel\Module\Settings\Service\SettingDefinition;
use SymSvel\Module\Settings\Service\SettingDefinitionProviderInterface;

final class FacebookLoginSettingProvider implements SettingDefinitionProviderInterface
{
    public function definitions(): iterable
    {
        yield new SettingDefinition(key: 'enabled', label: 'Activer la connexion Facebook', group: 'facebook-login', type: 'boolean', required: true, defaultValue: '0');
        yield new SettingDefinition(key: 'app_id', label: 'Identifiant application Meta', group: 'facebook-login');
        yield new SettingDefinition(key: 'app_secret', label: 'Secret application Meta', group: 'facebook-login', secret: true);
    }
}

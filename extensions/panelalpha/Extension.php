<?php

declare(strict_types=1);

namespace Keel\Extensions\panelalpha;

use App\Domain\Extensions\AsksForServerSettings;
use App\Domain\Extensions\ExtensionApi;
use App\Domain\Extensions\ProvidesProvisioning;
use App\Domain\Provisioning\ProvisioningModule;
use App\Domain\Provisioning\Server;

require_once __DIR__ . '/PanelAlphaApi.php';
require_once __DIR__ . '/PanelAlphaModule.php';

final class Extension implements ProvidesProvisioning, AsksForServerSettings
{
    public function key(): string
    {
        return 'panelalpha';
    }

    public function name(): string
    {
        return 'PanelAlpha';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function author(): string
    {
        return 'Havenswift Hosting Ltd';
    }

    public function description(): string
    {
        return 'WordPress hosting services on a PanelAlpha panel.';
    }

    public function apiVersion(): int
    {
        return ExtensionApi::CURRENT;
    }

    public function module(Server $server): ProvisioningModule
    {
        return new PanelAlphaModule($server);
    }

    public function serverSettingFields(): array
    {
        return [
            'login_url' => [
                'label' => 'Customer sign-in address',
                'help'  => 'The PanelAlpha page your customers sign in on, such as https://panel.example.com. It goes in the welcome email. Leave empty to leave it out.',
            ],
        ];
    }
}

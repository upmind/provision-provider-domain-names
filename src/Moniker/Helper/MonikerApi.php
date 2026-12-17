<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Moniker\Helper;

use Upmind\ProvisionProviders\DomainNames\InternetBS\Helper\InternetBSApi;

/**
 * Moniker API client
 */
class MonikerApi extends InternetBSApi
{
    public function getApiBaseUrl(): string
    {
        return $this->configuration->isSandbox()
            ? 'https://testapi.moniker.com'
            : 'https://api.moniker.com';
    }
}

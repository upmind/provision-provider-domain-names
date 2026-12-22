<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\Moniker;

use Upmind\ProvisionProviders\DomainNames\InternetBS\Provider as InternetBSProvider;
use Upmind\ProvisionProviders\DomainNames\Moniker\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\Moniker\Helper\MonikerApi;
use Upmind\ProvisionProviders\DomainNames\Moniker\Provider;
use Upmind\ProvisionProviders\DomainNames\Tests\Unit\InternetBS\ProviderTest as InternetBSProviderTest;

/**
 * Moniker runs on the Internet.bs platform and inherits the InternetBS provider, so this runs the InternetBS
 * provider tests against the Moniker provider, URLs and credentials.
 */
class ProviderTest extends InternetBSProviderTest
{
    public function test_about_provider(): void
    {
        $this->assertSame('Moniker', Provider::aboutProvider()->name);
    }

    protected function expectedBaseUrl(): string
    {
        return 'https://testapi.moniker.com';
    }

    protected function expectedCredentials(): array
    {
        return [
            'ApiKey' => 'monikerapi',
            'Password' => 'monikerpass',
        ];
    }

    /**
     * @param array<int,\GuzzleHttp\Psr7\Response|\Throwable> $responses
     */
    protected function createProvider(array $responses): InternetBSProvider
    {
        $configuration = new Configuration([
            'username' => 'monikerapi',
            'password' => 'monikerpass',
            'sandbox' => true,
        ]);

        return $this->withApi(
            new Provider($configuration),
            new MonikerApi($this->createClient($responses), $configuration)
        );
    }
}

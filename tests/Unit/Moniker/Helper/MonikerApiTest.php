<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\Moniker\Helper;

use Upmind\ProvisionProviders\DomainNames\Moniker\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\Moniker\Helper\MonikerApi;
use Upmind\ProvisionProviders\DomainNames\Tests\Unit\InternetBS\Helper\InternetBSApiTest;

/**
 * Moniker runs on the Internet.bs platform, so this runs the InternetBS API tests against MonikerApi as well,
 * and checks what Moniker overrides: the URLs, and the API key stored in `username`.
 */
class MonikerApiTest extends InternetBSApiTest
{
    public function test_api_base_url_depends_on_sandbox(): void
    {
        $this->assertSame('https://testapi.moniker.com', $this->createMonikerApi(true)->getApiBaseUrl());
        $this->assertSame('https://api.moniker.com', $this->createMonikerApi(false)->getApiBaseUrl());
        $this->assertSame('https://api.moniker.com', $this->createMonikerApi(null)->getApiBaseUrl());
    }

    public function test_configuration_uses_username_as_api_key(): void
    {
        $configuration = new Configuration([
            'username' => 'my-api-key',
            'password' => 'my-password',
        ]);

        $this->assertSame('my-api-key', $configuration->getApiKey());
        $this->assertSame('my-password', $configuration->getPassword());
        $this->assertFalse($configuration->isSandbox());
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
    protected function createApi(array $responses): MonikerApi
    {
        return new MonikerApi($this->createClient($responses), new Configuration([
            'username' => 'monikerapi',
            'password' => 'monikerpass',
            'sandbox' => true,
        ]));
    }

    private function createMonikerApi(?bool $sandbox): MonikerApi
    {
        return new MonikerApi($this->createClient([]), new Configuration([
            'username' => 'monikerapi',
            'password' => 'monikerpass',
            'sandbox' => $sandbox,
        ]));
    }
}

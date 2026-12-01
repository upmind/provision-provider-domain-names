<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\RealtimeRegister\Helper;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Upmind\ProvisionBase\Exception\InvalidDataSetException;
use Upmind\ProvisionProviders\DomainNames\Data\ContactParams;
use Upmind\ProvisionProviders\DomainNames\RealtimeRegister\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\RealtimeRegister\Helper\RealtimeRegisterApi;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;

class RealtimeRegisterApiContactBrandTest extends TestCase
{
    /**
     * @var array History of requests made (for request inspection)
     */
    protected array $requestHistory = [];

    public function test_create_contact_sends_configured_brand(): void
    {
        $this->createApi(['brand' => 'my-brand'])->createContact($this->contactParams());

        $this->assertSame('my-brand', $this->getRequestBody()['brand'] ?? null);
    }

    public function test_create_contact_omits_brand_when_not_configured(): void
    {
        $this->createApi([])->createContact($this->contactParams());

        $this->assertArrayNotHasKey('brand', $this->getRequestBody());
    }

    public function test_create_contact_omits_brand_when_empty(): void
    {
        $this->createApi(['brand' => ''])->createContact($this->contactParams());

        $this->assertArrayNotHasKey('brand', $this->getRequestBody());
    }

    /**
     * @dataProvider invalidBrandProvider
     */
    #[DataProvider('invalidBrandProvider')]
    public function test_configuration_rejects_invalid_brand(string $brand): void
    {
        $this->expectException(InvalidDataSetException::class);

        $this->configuration(['brand' => $brand])->validateIfNotYetValidated();
    }

    public static function invalidBrandProvider(): array
    {
        return [
            'too short' => ['ab'],
            'too long' => [str_repeat('a', 41)],
            'invalid characters' => ['my brand!'],
        ];
    }

    protected function createApi(array $config): RealtimeRegisterApi
    {
        $this->requestHistory = [];

        $handlerStack = HandlerStack::create(new MockHandler([new Response(201)]));
        $handlerStack->push(Middleware::history($this->requestHistory));

        return new RealtimeRegisterApi(new Client(['handler' => $handlerStack]), $this->configuration($config));
    }

    protected function configuration(array $config): Configuration
    {
        return new Configuration(array_merge([
            'customer' => 'test_customer',
            'api_key' => 'test_api_key',
        ], $config));
    }

    protected function contactParams(): ContactParams
    {
        return new ContactParams([
            'name' => 'Test Person',
            'email' => 'test@example.com',
            'phone' => '+44.1234567890',
            'address1' => '1 Test Street',
            'city' => 'London',
            'postcode' => 'SW1A 1AA',
            'country_code' => 'GB',
        ]);
    }

    protected function getRequestBody(): array
    {
        $this->assertCount(1, $this->requestHistory);

        return json_decode((string) $this->requestHistory[0]['request']->getBody(), true);
    }
}

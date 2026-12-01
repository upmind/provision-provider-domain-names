<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\OpusDNS;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use ReflectionProperty;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionProviders\DomainNames\Data\RemoveGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\OpusDNS\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\OpusDNS\Helper\OpusDnsApi;
use Upmind\ProvisionProviders\DomainNames\OpusDNS\Provider;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;
use Upmind\ProvisionProviders\DomainNames\Tests\Unit\OpusDNS\Mocks\OpusDnsResponseFactory;

class ProviderTest extends TestCase
{
    /**
     * @var array History of requests made (for request inspection)
     */
    protected array $requestHistory = [];

    /**
     * Create a Provider whose API client uses mocked responses.
     *
     * @param Response[] $responses
     */
    protected function createProviderWithMockedResponses(array $responses): Provider
    {
        $this->requestHistory = [];

        $handlerStack = HandlerStack::create(new MockHandler($responses));
        $handlerStack->push(Middleware::history($this->requestHistory));

        $configuration = new Configuration([
            'api_key' => 'test_api_key',
            'sandbox' => true,
        ]);

        $provider = new Provider($configuration);

        $apiProperty = new ReflectionProperty(Provider::class, 'api');
        $apiProperty->setAccessible(true);
        $apiProperty->setValue($provider, new OpusDnsApi($configuration, new Client(['handler' => $handlerStack])));

        return $provider;
    }

    /**
     * @return string[] e.g. ['GET /v1/domains/example.com', ...]
     */
    protected function getRequestLines(): array
    {
        return array_map(
            static fn (array $transaction): string => $transaction['request']->getMethod()
                . ' ' . $transaction['request']->getUri()->getPath(),
            $this->requestHistory
        );
    }

    protected function removeGlueRecordParams(string $hostname): RemoveGlueRecordParams
    {
        return RemoveGlueRecordParams::create([
            'sld' => 'example',
            'tld' => 'com',
            'hostname' => $hostname,
        ]);
    }

    public function test_remove_glue_record_deletes_host_and_returns_remaining_glue_records(): void
    {
        $domain = OpusDnsResponseFactory::domainResponse(['name' => 'example.com', 'hosts' => []]);

        $provider = $this->createProviderWithMockedResponses([
            new Response(204), // DELETE host
            OpusDnsResponseFactory::jsonResponse($domain), // remaining glue records
        ]);

        $result = $provider->removeGlueRecord($this->removeGlueRecordParams('NS1'));

        $this->assertSame([
            'DELETE /v1/hosts/ns1.example.com',
            'GET /v1/domains/example.com',
        ], $this->getRequestLines());

        $this->assertSame([], $result->glue_records);
        $this->assertSame('Glue record ns1.example.com removed', $result->getMessage());
    }

    public function test_remove_glue_record_fails_when_host_is_in_use(): void
    {
        $provider = $this->createProviderWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::problemResponse(
                    409,
                    'host-in-use',
                    'Host is linked to one or more domains',
                    'ERROR_HOST_IN_USE'
                ),
                409
            ),
        ]);

        try {
            $provider->removeGlueRecord($this->removeGlueRecordParams('ns1.example.com'));
            $this->fail('Expected ProvisionFunctionError');
        } catch (ProvisionFunctionError $e) {
            $this->assertSame(
                'Provider API Error [409]: Glue record is in use as a nameserver by one or more domains; '
                . 'update their nameservers first',
                $e->getMessage()
            );
        }

        // Only the delete attempt was made; nameservers were not touched
        $this->assertSame(['DELETE /v1/hosts/ns1.example.com'], $this->getRequestLines());
    }
}

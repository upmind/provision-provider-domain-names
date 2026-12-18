<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\ConnectReseller;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionProviders\DomainNames\ConnectReseller\Data\ConnectResellerConfiguration;
use Upmind\ProvisionProviders\DomainNames\ConnectReseller\Provider;
use Upmind\ProvisionProviders\DomainNames\Data\DacDomain;
use Upmind\ProvisionProviders\DomainNames\Data\DacParams;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;

class ProviderDomainAvailabilityCheckTest extends TestCase
{
    /**
     * @var array History of requests made (for request inspection)
     */
    protected array $requestHistory = [];

    public function test_domain_availability_check_maps_bulk_response(): void
    {
        $provider = $this->createProviderWithMockedResponses(
            $this->bulkResponse([
                $this->bulkResult('example.com', 'Standard', false),
                $this->bulkResult('example.org', 'Standard', true),
                $this->bulkResult('Example.IO', 'Premium', true),
            ])
        );

        $result = $provider->domainAvailabilityCheck($this->dacParams('example', ['com', 'org', 'io', 'xyz']));

        $domains = $this->keyByDomain($result->domains);

        $this->assertSame(['example.com', 'example.org', 'example.io', 'example.xyz'], array_keys($domains));

        $this->assertDacDomain(
            $domains['example.com'],
            'com',
            false,
            true,
            false,
            'Domain is not available to register'
        );
        $this->assertDacDomain($domains['example.org'], 'org', true, false, false, 'Domain is available to register');
        $this->assertDacDomain(
            $domains['example.io'],
            'io',
            true,
            false,
            true,
            'Premium domain is available to register'
        );
        $this->assertDacDomain(
            $domains['example.xyz'],
            'xyz',
            false,
            false,
            false,
            'Unable to determine domain availability'
        );
    }

    public function test_domain_availability_check_rejects_available_domain_with_unknown_type(): void
    {
        $provider = $this->createProviderWithMockedResponses(
            $this->bulkResponse([
                ['websiteName' => 'example.com', 'domainType' => '-', 'available' => true],
                ['websiteName' => 'example.net', 'available' => true],
            ])
        );

        $result = $provider->domainAvailabilityCheck($this->dacParams('example', ['com', 'net']));

        $domains = $this->keyByDomain($result->domains);

        foreach (['com', 'net'] as $tld) {
            $this->assertDacDomain(
                $domains['example.' . $tld],
                $tld,
                false,
                false,
                false,
                'Unable to determine domain availability'
            );
        }
    }

    public function test_domain_availability_check_sends_normalized_unique_domains(): void
    {
        $provider = $this->createProviderWithMockedResponses($this->bulkResponse([]));

        $result = $provider->domainAvailabilityCheck($this->dacParams('Example', ['com', '.COM', 'net']));

        $this->assertCount(2, $result->domains);
        $this->assertCount(1, $this->requestHistory);

        /** @var RequestInterface $request */
        $request = $this->requestHistory[0]['request'];
        parse_str($request->getUri()->getQuery(), $query);

        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('/ConnectReseller/ESHOP/bulkDomainCheck', $request->getUri()->getPath());
        $this->assertSame('example.com,example.net', $query['websiteNames']);
        $this->assertSame('test_api_key', $query['APIKey']);
    }

    public function test_domain_availability_check_chunks_requests_by_100_domains(): void
    {
        $tlds = array_map(fn (int $i): string => 'tld' . $i, range(1, 101));

        $provider = $this->createProviderWithMockedResponses($this->bulkResponse([]), $this->bulkResponse([]));

        $result = $provider->domainAvailabilityCheck($this->dacParams('example', $tlds));

        $this->assertCount(101, $result->domains);
        $this->assertCount(2, $this->requestHistory);

        $domainCounts = array_map(function (array $transaction): int {
            parse_str($transaction['request']->getUri()->getQuery(), $query);

            return count(explode(',', $query['websiteNames']));
        }, $this->requestHistory);

        $this->assertSame([100, 1], $domainCounts);
    }

    public function test_domain_availability_check_keeps_results_with_400_status(): void
    {
        $provider = $this->createProviderWithMockedResponses(
            $this->bulkResponse([
                ['websiteName' => 'example.com', 'domainType' => '-', 'available' => false],
            ], 400, 'Not Available')
        );

        $result = $provider->domainAvailabilityCheck($this->dacParams('example', ['com']));

        $this->assertDacDomain($result->domains[0], 'com', false, true, false, 'Domain is not available to register');
    }

    public function test_domain_availability_check_throws_error_without_results(): void
    {
        $provider = $this->createProviderWithMockedResponses(json_encode([
            'responseMsg' => ['message' => 'Invalid API Key', 'id' => 0, 'reason' => null, 'statusCode' => 401],
            'responseData' => null,
        ]));

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('Invalid API Key');

        $provider->domainAvailabilityCheck($this->dacParams('example', ['com']));
    }

    protected function createProviderWithMockedResponses(string ...$responseBodies): Provider
    {
        $this->requestHistory = [];

        $handlerStack = HandlerStack::create(new MockHandler(array_map(
            fn (string $body): Response => new Response(200, ['Content-Type' => 'application/json'], $body),
            $responseBodies
        )));
        $handlerStack->push(Middleware::history($this->requestHistory));

        $configuration = new ConnectResellerConfiguration(['api_key' => 'test_api_key']);

        return new class ($configuration, $handlerStack) extends Provider {
            private HandlerStack $handlerStack;

            public function __construct(ConnectResellerConfiguration $configuration, HandlerStack $handlerStack)
            {
                parent::__construct($configuration);
                $this->handlerStack = $handlerStack;
            }

            protected function getGuzzleHandlerStack(bool $debugLog = false): HandlerStack
            {
                return $this->handlerStack;
            }
        };
    }

    /**
     * @param array<int, array<string, mixed>> $results
     */
    protected function bulkResponse(array $results, int $statusCode = 200, string $message = 'Success'): string
    {
        return json_encode([
            'responseMsg' => ['message' => $message, 'id' => 0, 'reason' => null, 'statusCode' => $statusCode],
            'responseData' => $results,
        ]);
    }

    /**
     * Build one bulk check result item, in the shape the live API returns.
     *
     * @return array<string, mixed>
     */
    protected function bulkResult(string $domain, string $domainType, bool $available): array
    {
        return [
            'websiteName' => $domain,
            'registrationFee' => 1.0,
            'domainType' => $domainType,
            'available' => $available,
        ];
    }

    /**
     * @param string[] $tlds
     */
    protected function dacParams(string $sld, array $tlds): DacParams
    {
        return new DacParams([
            'sld' => $sld,
            'tlds' => $tlds,
        ]);
    }

    /**
     * @param DacDomain[] $dacDomains
     *
     * @return array<string, DacDomain>
     */
    protected function keyByDomain(array $dacDomains): array
    {
        $domains = [];

        foreach ($dacDomains as $dacDomain) {
            $domains[$dacDomain->domain] = $dacDomain;
        }

        return $domains;
    }

    protected function assertDacDomain(
        DacDomain $dacDomain,
        string $tld,
        bool $canRegister,
        bool $canTransfer,
        bool $isPremium,
        string $description
    ): void {
        $this->assertSame($tld, $dacDomain->tld);
        $this->assertSame($canRegister, $dacDomain->can_register);
        $this->assertSame($canTransfer, $dacDomain->can_transfer);
        $this->assertSame($isPremium, $dacDomain->is_premium);
        $this->assertSame($description, $dacDomain->description);
    }
}

<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\LogicBoxes;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionProviders\DomainNames\Data\DacDomain;
use Upmind\ProvisionProviders\DomainNames\Data\DacParams;
use Upmind\ProvisionProviders\DomainNames\LogicBoxes\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\LogicBoxes\Provider;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;

class ProviderDomainAvailabilityCheckTest extends TestCase
{
    /**
     * @var array<int, array{request: RequestInterface}>
     */
    private array $requestHistory = [];

    public function test_maps_statuses_and_checks_premium_for_available_domains(): void
    {
        $provider = $this->createProvider([
            $this->jsonResponse([
                'example.com' => ['classkey' => 'domcno', 'status' => 'regthroughothers'],
                'example.net' => ['classkey' => 'dotnet', 'status' => 'available'],
                'example.xyz' => ['classkey' => 'dotxyz', 'status' => 'available'],
                'example.org' => ['classkey' => 'domorg', 'status' => 'regthroughus'],
                'example.io' => ['classkey' => 'dotio', 'status' => 'unknown'],
            ]),
            $this->jsonResponse(['premium' => 'false']), // example.net
            $this->jsonResponse(['premium' => 'true']), // example.xyz
        ]);

        $result = $provider->domainAvailabilityCheck(DacParams::create([
            'sld' => 'Example',
            'tlds' => ['com', '.net', 'xyz', 'org', 'io', 'co.uk'],
        ]));

        $domains = [];
        foreach ($result->domains as $domain) {
            $domains[$domain->domain] = $domain;
        }

        $this->assertSame(
            ['example.com', 'example.net', 'example.xyz', 'example.org', 'example.io', 'example.co.uk'],
            array_keys($domains)
        );

        $this->assertDac($domains['example.com'], 'com', false, true, false);
        $this->assertDac($domains['example.net'], 'net', true, false, false);
        $this->assertDac($domains['example.xyz'], 'xyz', true, false, true);
        $this->assertDac($domains['example.org'], 'org', false, true, false);
        $this->assertDac($domains['example.io'], 'io', false, false, false);
        $this->assertDac($domains['example.co.uk'], 'co.uk', false, false, false);

        // 1x available.json + 1x premium-check.json per available domain
        $this->assertCount(3, $this->requestHistory);

        $availabilityRequest = $this->requestHistory[0]['request'];
        $this->assertSame('GET', $availabilityRequest->getMethod());
        $this->assertStringEndsWith('/api/domains/available.json', $availabilityRequest->getUri()->getPath());
        $query = $availabilityRequest->getUri()->getQuery();
        $this->assertStringContainsString('domain-name=example&', $query);
        $this->assertStringContainsString('tlds=com&tlds=net&tlds=xyz&tlds=org&tlds=io&tlds=co.uk', $query);

        $premiumRequest = $this->requestHistory[1]['request'];
        $this->assertStringEndsWith('/api/domains/premium-check.json', $premiumRequest->getUri()->getPath());
        $this->assertStringContainsString('domain-name=example.net', $premiumRequest->getUri()->getQuery());
        $this->assertStringContainsString(
            'domain-name=example.xyz',
            $this->requestHistory[2]['request']->getUri()->getQuery()
        );
    }

    public function test_premium_check_failure_does_not_fail_availability_result(): void
    {
        $provider = $this->createProvider([
            $this->jsonResponse(['example.com' => ['classkey' => 'domcno', 'status' => 'available']]),
            $this->jsonResponse(['status' => 'ERROR', 'message' => 'Something went wrong']),
        ]);

        $result = $provider->domainAvailabilityCheck(DacParams::create([
            'sld' => 'example',
            'tlds' => ['com'],
        ]));

        $domain = $result->domains[0];
        $this->assertDac($domain, 'com', true, false, false);
        $this->assertStringContainsString('premium status could not be determined', $domain->description);
        $this->assertStringNotContainsString('Something went wrong', $domain->description);
    }

    public function test_premium_check_connection_failure_does_not_fail_availability_result(): void
    {
        $provider = $this->createProvider([
            $this->jsonResponse(['example.com' => ['classkey' => 'domcno', 'status' => 'available']]),
            new ConnectException('Connection timed out', new Request('GET', '/')),
        ]);

        $result = $provider->domainAvailabilityCheck(DacParams::create([
            'sld' => 'example',
            'tlds' => ['com'],
        ]));

        $this->assertDac($result->domains[0], 'com', true, false, false);
    }

    public function test_premium_not_supported_is_reported_as_not_premium(): void
    {
        $provider = $this->createProvider([
            $this->jsonResponse(['example.com' => ['classkey' => 'domcno', 'status' => 'available']]),
            $this->jsonResponse(['status' => 'ERROR', 'message' => 'Premium Domains not supported'], 500),
        ]);

        $result = $provider->domainAvailabilityCheck(DacParams::create([
            'sld' => 'example',
            'tlds' => ['com'],
        ]));

        $this->assertDac($result->domains[0], 'com', true, false, false);
        $this->assertSame('Domain is available to register', $result->domains[0]->description);
    }

    public function test_unexpected_premium_response_is_reported_as_undetermined(): void
    {
        $provider = $this->createProvider([
            $this->jsonResponse(['example.com' => ['classkey' => 'domcno', 'status' => 'available']]),
            $this->jsonResponse([]),
        ]);

        $result = $provider->domainAvailabilityCheck(DacParams::create([
            'sld' => 'example',
            'tlds' => ['com'],
        ]));

        $this->assertDac($result->domains[0], 'com', true, false, false);
        $this->assertStringContainsString(
            'premium status could not be determined',
            $result->domains[0]->description
        );
    }

    public function test_availability_api_error_throws(): void
    {
        $provider = $this->createProvider([
            $this->jsonResponse(['status' => 'ERROR', 'message' => 'Invalid TLD'], 500),
        ]);

        $this->expectException(ProvisionFunctionError::class);

        $provider->domainAvailabilityCheck(DacParams::create([
            'sld' => 'example',
            'tlds' => ['com'],
        ]));
    }

    private function assertDac(
        DacDomain $domain,
        string $tld,
        bool $canRegister,
        bool $canTransfer,
        bool $isPremium
    ): void {
        $this->assertSame($tld, $domain->tld, $domain->domain . ' tld');
        $this->assertSame($canRegister, $domain->can_register, $domain->domain . ' can_register');
        $this->assertSame($canTransfer, $domain->can_transfer, $domain->domain . ' can_transfer');
        $this->assertSame($isPremium, $domain->is_premium, $domain->domain . ' is_premium');
        $this->assertNotSame('', $domain->description);
    }

    /**
     * @param mixed[] $data
     */
    private function jsonResponse(array $data, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($data));
    }

    /**
     * @param array<Response|\Throwable> $responses
     */
    private function createProvider(array $responses): Provider
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requestHistory));

        $configuration = new Configuration([
            'reseller_id' => '12345',
            'api_key' => 'test-key',
            'sandbox' => true,
        ]);

        return new class ($configuration, $stack) extends Provider {
            private HandlerStack $stack;

            public function __construct(Configuration $configuration, HandlerStack $stack)
            {
                parent::__construct($configuration);
                $this->stack = $stack;
            }

            protected function getGuzzleHandlerStack(bool $debugLog = false): HandlerStack
            {
                return $this->stack;
            }
        };
    }
}

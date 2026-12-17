<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\InternetBS\Helper;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionProviders\DomainNames\Data\DacDomain;
use Upmind\ProvisionProviders\DomainNames\InternetBS\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\InternetBS\Helper\InternetBSApi;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;

class InternetBSApiTest extends TestCase
{
    /**
     * @var array<int,array{request:RequestInterface}> Requests sent to the mock handler
     */
    protected array $requestHistory = [];

    public function test_check_multiple_domains_maps_available_and_unavailable_domains(): void
    {
        $api = $this->createApi([
            $this->checkResponse('AVAILABLE', 'example.com'),
            $this->checkResponse('UNAVAILABLE', 'example.net'),
        ]);

        $domains = $api->checkMultipleDomains(['example.com', 'example.net']);

        $this->assertCount(2, $domains);
        $this->assertDacDomain($domains[0], 'example.com', 'com', true, false, 'Domain is available to register');
        $this->assertDacDomain($domains[1], 'example.net', 'net', false, true, 'Domain is not available to register');
    }

    public function test_check_multiple_domains_reports_a_failed_domain_without_failing_the_others(): void
    {
        $api = $this->createApi([
            $this->checkResponse('AVAILABLE', 'example.com'),
            $this->failureResponse('The domain example.co.ke does not have a supported extension!', 100004),
            $this->checkResponse('UNAVAILABLE', 'example.net'),
        ]);

        $domains = $api->checkMultipleDomains(['example.com', 'example.co.ke', 'example.net']);

        $this->assertCount(3, $domains);
        $this->assertDacDomain($domains[0], 'example.com', 'com', true, false, 'Domain is available to register');
        $this->assertDacDomain(
            $domains[1],
            'example.co.ke',
            'co.ke',
            false,
            false,
            'Provider API Error: The domain example.co.ke does not have a supported extension!'
        );
        $this->assertDacDomain($domains[2], 'example.net', 'net', false, true, 'Domain is not available to register');
    }

    public function test_check_multiple_domains_throws_when_every_domain_fails(): void
    {
        $api = $this->createApi([
            $this->failureResponse('Invalid API key and/or Password', 107002),
            $this->failureResponse('Invalid API key and/or Password', 107002),
        ]);

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('Provider API Error: Invalid API key and/or Password');

        $api->checkMultipleDomains(['example.com', 'example.net']);
    }

    public function test_check_multiple_domains_reports_a_connection_error_without_failing_the_others(): void
    {
        $api = $this->createApi([
            $this->checkResponse('AVAILABLE', 'example.com'),
            new ConnectException('Connection timed out', new Request('POST', 'https://testapi.internet.bs/Domain/Check')),
        ]);

        $domains = $api->checkMultipleDomains(['example.com', 'example.net']);

        $this->assertCount(2, $domains);
        $this->assertDacDomain($domains[0], 'example.com', 'com', true, false, 'Domain is available to register');
        $this->assertDacDomain($domains[1], 'example.net', 'net', false, false, 'Domain availability check failed');
    }

    public function test_check_multiple_domains_sends_one_request_per_domain_with_credentials(): void
    {
        $api = $this->createApi([
            $this->checkResponse('AVAILABLE', 'example.com'),
            $this->checkResponse('AVAILABLE', 'example.net'),
        ]);

        $api->checkMultipleDomains(['example.com', 'example.net']);

        $this->assertCount(2, $this->requestHistory);

        foreach (['example.com', 'example.net'] as $i => $domain) {
            $request = $this->requestHistory[$i]['request'];
            parse_str($request->getUri()->getQuery(), $query);

            $this->assertSame('POST', $request->getMethod());
            $this->assertSame('https://testapi.internet.bs/Domain/Check', (string)$request->getUri()->withQuery(''));
            $this->assertSame([
                'Domain' => $domain,
                'ApiKey' => 'testapi',
                'Password' => 'testpass',
                'ResponseFormat' => 'JSON',
            ], $query);
        }
    }

    /**
     * @param array<int,Response|\Throwable> $responses
     */
    protected function createApi(array $responses): InternetBSApi
    {
        return new InternetBSApi($this->createClient($responses), new Configuration([
            'api_key' => 'testapi',
            'password' => 'testpass',
            'sandbox' => true,
        ]));
    }

    /**
     * @param array<int,Response|\Throwable> $responses Returned in the order the requests are sent
     */
    protected function createClient(array $responses): Client
    {
        $this->requestHistory = [];

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requestHistory));

        return new Client(['handler' => $stack]);
    }

    protected function checkResponse(string $status, string $domain): Response
    {
        return $this->jsonResponse([
            'transactid' => 'abc123',
            'status' => $status,
            'domain' => $domain,
            'minregperiod' => '1Y',
            'maxregperiod' => '10Y',
            'registrarlockallowed' => 'YES',
            'privatewhoisallowed' => 'YES',
            'realtimeregistration' => 'YES',
            'price' => ['ispremium' => 'NO'],
        ]);
    }

    protected function failureResponse(string $message, int $code): Response
    {
        return $this->jsonResponse([
            'transactid' => 'abc123',
            'status' => 'FAILURE',
            'message' => $message,
            'code' => $code,
        ]);
    }

    protected function jsonResponse(array $data): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($data));
    }

    protected function assertDacDomain(
        DacDomain $dacDomain,
        string $domain,
        string $tld,
        bool $canRegister,
        bool $canTransfer,
        string $description
    ): void {
        $this->assertSame($domain, $dacDomain->domain);
        $this->assertSame($tld, $dacDomain->tld);
        $this->assertSame($canRegister, $dacDomain->can_register);
        $this->assertSame($canTransfer, $dacDomain->can_transfer);
        $this->assertFalse($dacDomain->is_premium);
        $this->assertSame($description, $dacDomain->description);
    }
}

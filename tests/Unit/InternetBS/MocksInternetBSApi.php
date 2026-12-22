<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\InternetBS;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Mocked Internet.bs platform API responses, based on real sandbox responses.
 *
 * Moniker runs on the same platform, so its tests override expectedBaseUrl() and expectedCredentials().
 */
trait MocksInternetBSApi
{
    /**
     * @var array<int,array{request:RequestInterface}> Requests sent to the mock handler
     */
    protected array $requestHistory = [];

    protected function expectedBaseUrl(): string
    {
        return 'https://testapi.internet.bs';
    }

    /**
     * @return array<string,string> Credentials sent with every request
     */
    protected function expectedCredentials(): array
    {
        return [
            'ApiKey' => 'testapi',
            'Password' => 'testpass',
        ];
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

    /**
     * Assert the request was a POST to the command, with the parameters and credentials in the form body.
     *
     * @param array<string,string> $params
     */
    protected function assertRequestSent(int $index, string $command, array $params): void
    {
        $this->assertArrayHasKey($index, $this->requestHistory, sprintf('Request %d was not sent', $index));

        $request = $this->requestHistory[$index]['request'];
        parse_str((string)$request->getBody(), $body);

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame($this->expectedBaseUrl() . $command, (string)$request->getUri());
        $this->assertSame('', $request->getUri()->getQuery(), 'Parameters must not be in the URL');
        $this->assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
        $this->assertSame(array_merge($params, $this->expectedCredentials(), ['ResponseFormat' => 'JSON']), $body);
    }

    protected function jsonResponse(array $data): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($data));
    }

    protected function successResponse(array $data = []): Response
    {
        return $this->jsonResponse(array_merge(['transactid' => 'abc123', 'status' => 'SUCCESS'], $data));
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

    /**
     * @param string[] $statuses
     */
    protected function registryStatusResponse(string $domain, array $statuses): Response
    {
        return $this->jsonResponse([
            'transactid' => 'abc123',
            'domain' => $domain,
            'registrystatus' => $statuses,
            'status' => 'SUCCESS',
        ]);
    }

    /**
     * Domain/Transfer/History, oldest entry first.
     *
     * @param array<int,array{0:string,1:string,2:string}> $entries [date, statusmessage, statuscode]
     */
    protected function transferHistoryResponse(string $domain, array $entries): Response
    {
        return $this->successResponse([
            'domain' => $domain,
            'history' => array_map(function (array $entry): array {
                return [
                    'date' => $entry[0],
                    'time' => '14:33:56',
                    'statusmessage' => $entry[1],
                    'statuscode' => $entry[2],
                    'additionaldata' => '',
                ];
            }, $entries),
        ]);
    }

    /**
     * Domain/Info while a transfer into the account is pending.
     */
    protected function pendingTransferInfoResponse(string $domain): Response
    {
        return $this->successResponse([
            'domain' => $domain,
            'expirationdate' => 'n/a',
            'registrationdate' => 'n/a',
            'paiduntil' => 'n/a',
            'registrarlock' => 'NOTADMITTED',
            'autorenew' => 'NO',
            'privatewhois' => 'DISABLED',
            'whoisprivacy' => 'off',
            'domainstatus' => 'PENDING TRANSFER',
            'transfercancelable' => 'Yes',
            'transferresendauthmailpossible' => 'No',
            'transferstatusname' => 'Pending Execution',
            'price' => ['ispremium' => 'NO'],
        ]);
    }

    /**
     * @param string $expirationDate Y/m/d, as returned by the API
     */
    protected function domainInfoResponse(
        string $domain,
        string $expirationDate,
        string $domainStatus = 'REGISTRAR LOCKED'
    ): Response
    {
        $contact = function (string $firstName, string $lastName): array {
            return [
                'firstname' => $firstName,
                'lastname' => $lastName,
                'organization' => 'Upmind Test Ltd',
                'email' => 'domains-test@example.com',
                'phonenumber' => '+44.2071234567',
                'countrycode' => 'GB',
                'state' => 'London',
                'city' => 'London',
                'street' => '1 Test Street',
                'street2' => '',
                'postalcode' => 'SW1A 1AA',
            ];
        };

        return $this->successResponse([
            'domain' => $domain,
            'expirationdate' => $expirationDate,
            'registrationdate' => '2026/12/17',
            'paiduntil' => $expirationDate,
            'registrarlock' => 'ENABLED',
            'autorenew' => 'NO',
            'privatewhois' => 'DISABLED',
            'whoisprivacy' => 'off',
            'domainstatus' => $domainStatus,
            'contacts' => [
                'billing' => $contact('Bill', 'Ing'),
                'technical' => $contact('Te', 'Ch'),
                'admin' => $contact('Ad', 'Min'),
                'registrant' => $contact('Reg', 'Istrant'),
                'privatewhois' => 0,
            ],
            'transferauthinfo' => 'example-auth-code',
            'dnssec' => 'disabled',
            'price' => ['ispremium' => 'NO'],
        ]);
    }

    /**
     * @param array<string,string[]> $hosts IPs keyed by hostname
     */
    protected function hostListResponse(array $hosts): Response
    {
        $hostList = [];
        $i = 1;

        // the API keys hosts and their IPs from 1
        foreach ($hosts as $hostname => $ips) {
            $hostList[(string)$i++] = [
                'hostname' => $hostname,
                'ipcount' => count($ips),
                'ip' => array_combine(array_map('strval', range(1, count($ips))), $ips),
            ];
        }

        return $this->successResponse([
            'total_hosts' => count($hosts),
            'host' => $hostList,
        ]);
    }

    protected function verificationInfoResponse(): Response
    {
        return $this->successResponse([
            'email' => 'domains-test@example.com',
            'initiationdate' => '2026/12/16',
            'expirationdate' => '2026/12/31',
            'repeatdate' => '2026/12/17',
            'currentstatus' => 'PENDING',
        ]);
    }
}

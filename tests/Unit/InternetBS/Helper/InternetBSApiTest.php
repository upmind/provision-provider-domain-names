<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\InternetBS\Helper;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use InvalidArgumentException;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionProviders\DomainNames\Data\DacDomain;
use Upmind\ProvisionProviders\DomainNames\Data\GlueRecord;
use Upmind\ProvisionProviders\DomainNames\InternetBS\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\InternetBS\Helper\InternetBSApi;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;
use Upmind\ProvisionProviders\DomainNames\Tests\Unit\InternetBS\MocksInternetBSApi;

class InternetBSApiTest extends TestCase
{
    use MocksInternetBSApi;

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
            new ConnectException('Connection timed out', new Request('POST', 'https://example.com/Domain/Check')),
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
        $this->assertRequestSent(0, '/Domain/Check', ['Domain' => 'example.com']);
        $this->assertRequestSent(1, '/Domain/Check', ['Domain' => 'example.net']);
    }

    public function test_post_request_sends_query_in_url_and_body_with_credentials_in_form_body(): void
    {
        $api = $this->createApi([
            $this->successResponse(),
        ]);

        $api->makeRequest('/Domain/Update', ['Domain' => 'example.com'], ['AutoRenew' => 'NO']);

        $request = $this->requestHistory[0]['request'];
        parse_str($request->getUri()->getQuery(), $query);
        parse_str((string)$request->getBody(), $body);

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame(['Domain' => 'example.com'], $query);
        $this->assertSame(
            array_merge(['AutoRenew' => 'NO'], $this->expectedCredentials(), ['ResponseFormat' => 'JSON']),
            $body
        );
    }

    public function test_get_request_sends_query_and_credentials_in_url(): void
    {
        $api = $this->createApi([
            $this->successResponse(),
        ]);

        $api->makeRequest('/Domain/Info', ['Domain' => 'example.com'], null, 'GET');

        $request = $this->requestHistory[0]['request'];
        parse_str($request->getUri()->getQuery(), $query);

        $this->assertSame('GET', $request->getMethod());
        $this->assertSame(
            array_merge(['Domain' => 'example.com'], $this->expectedCredentials(), ['ResponseFormat' => 'JSON']),
            $query
        );
        $this->assertSame('', (string)$request->getBody());
    }

    public function test_request_rejects_other_http_methods(): void
    {
        $api = $this->createApi([]);

        try {
            $api->makeRequest('/Domain/Info', [], ['Domain' => 'example.com'], 'PUT');

            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Invalid HTTP method: PUT', $e->getMessage());
        }

        $this->assertCount(0, $this->requestHistory);
    }

    public function test_get_latest_transfer_history(): void
    {
        $api = $this->createApi([
            $this->transferHistoryResponse('example.com', [
                ['2026/12/16', 'Transfer fee has been paid', 'TransferPaid'],
                ['2026/12/17', 'Pending Execution', 'PendingExecution'],
            ]),
        ]);

        $latest = $api->getLatestTransferHistory('example.com');

        $this->assertSame('Pending Execution', $latest['statusmessage']);
        $this->assertSame('2026/12/17', $latest['date']);
        $this->assertRequestSent(0, '/Domain/Transfer/History', ['Domain' => 'example.com']);
    }

    public function test_get_latest_transfer_history_empty(): void
    {
        $api = $this->createApi([
            $this->transferHistoryResponse('example.com', []),
        ]);

        $this->assertNull($api->getLatestTransferHistory('example.com'));
    }

    public function test_get_registry_statuses(): void
    {
        $api = $this->createApi([
            $this->registryStatusResponse('example.com', ['ok', 'clientTransferProhibited', 'inactive']),
        ]);

        $this->assertSame(['ok', 'clientTransferProhibited', 'inactive'], $api->getRegistryStatuses('example.com'));
        $this->assertRequestSent(0, '/Domain/RegistryStatus', ['Domain' => 'example.com']);
    }

    public function test_get_registry_statuses_returns_empty_list_without_statuses(): void
    {
        $api = $this->createApi([
            $this->successResponse(['domain' => 'example.com']),
        ]);

        $this->assertSame([], $api->getRegistryStatuses('example.com'));
    }

    public function test_get_registry_statuses_throws_for_domain_not_in_account(): void
    {
        $api = $this->createApi([
            $this->failureResponse('Permission denied! "example.com" permission is not granted.', 100005),
        ]);

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('permission is not granted');

        $api->getRegistryStatuses('example.com');
    }

    public function test_get_registrant_verification(): void
    {
        $api = $this->createApi([
            $this->verificationInfoResponse(),
        ]);

        $result = $api->getRegistrantVerification('example.com');

        $this->assertSame('PENDING', $result['currentstatus']);
        $this->assertSame('2026/12/31', $result['expirationdate']);
        $this->assertSame('domains-test@example.com', $result['email']);
        $this->assertRequestSent(0, '/Domain/RegistrantVerification/Info', ['Domain' => 'example.com']);
    }

    public function test_send_registrant_verification(): void
    {
        $api = $this->createApi([
            $this->successResponse(['operation' => 're-sent', 'currentstatus' => 'PENDING']),
        ]);

        $api->sendRegistrantVerification('example.com');

        $this->assertRequestSent(0, '/Domain/RegistrantVerification/Send', ['Domain' => 'example.com']);
    }

    public function test_list_glue_records_parses_hosts_and_ips(): void
    {
        $api = $this->createApi([
            $this->hostListResponse([
                'ns1.example.com' => ['1.1.1.1', '8.8.4.4'],
                'ns2.example.com' => ['1.0.0.1'],
            ]),
        ]);

        $glueRecords = $api->listGlueRecords('example.com');

        $this->assertCount(2, $glueRecords);
        $this->assertGlueRecord($glueRecords[0], 'ns1.example.com', ['1.1.1.1', '8.8.4.4']);
        $this->assertGlueRecord($glueRecords[1], 'ns2.example.com', ['1.0.0.1']);
        $this->assertRequestSent(0, '/Domain/Host/List', ['Domain' => 'example.com', 'CompactList' => 'no']);
    }

    public function test_list_glue_records_returns_empty_list_without_hosts(): void
    {
        $api = $this->createApi([
            $this->successResponse(['total_hosts' => 0, 'host' => []]),
        ]);

        $this->assertSame([], $api->listGlueRecords('example.com'));
    }

    public function test_set_glue_record_creates_a_new_host(): void
    {
        $api = $this->createApi([
            $this->hostListResponse(['ns2.example.com' => ['1.0.0.1']]),
            $this->successResponse(),
        ]);

        $api->setGlueRecord('example.com', 'ns1.example.com', ['1.1.1.1', '8.8.4.4']);

        $this->assertCount(2, $this->requestHistory);
        $this->assertRequestSent(1, '/Domain/Host/Create', [
            'Host' => 'ns1.example.com',
            'IP_List' => '1.1.1.1,8.8.4.4',
        ]);
    }

    public function test_set_glue_record_updates_an_existing_host(): void
    {
        $api = $this->createApi([
            $this->hostListResponse(['NS1.example.com' => ['9.9.9.9']]),
            $this->successResponse(['host' => 'ns1.example.com', 'ip' => ['1.1.1.1']]),
        ]);

        $api->setGlueRecord('example.com', 'ns1.example.com', ['1.1.1.1']);

        $this->assertCount(2, $this->requestHistory);
        $this->assertRequestSent(1, '/Domain/Host/Update', [
            'Host' => 'ns1.example.com',
            'IP_List' => '1.1.1.1',
        ]);
    }

    public function test_set_glue_record_throws_on_failure(): void
    {
        $api = $this->createApi([
            $this->hostListResponse([]),
            $this->failureResponse('"ns1.example.com" already exists!', 100022),
        ]);

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('already exists');

        $api->setGlueRecord('example.com', 'ns1.example.com', ['1.1.1.1']);
    }

    public function test_remove_glue_record(): void
    {
        $api = $this->createApi([
            $this->successResponse(),
        ]);

        $api->removeGlueRecord('ns1.example.com');

        $this->assertRequestSent(0, '/Domain/Host/Delete', ['Host' => 'ns1.example.com']);
    }

    public function test_change_tag_dot_uk(): void
    {
        $api = $this->createApi([
            $this->successResponse(['domain' => 'example.co.uk']),
        ]);

        $api->changeTagDotUk('example.co.uk', 'NOMINET');

        $this->assertRequestSent(0, '/Domain/ChangeTag/DotUK', ['Domain' => 'example.co.uk', 'NewTag' => 'NOMINET']);
    }

    public function test_change_tag_dot_uk_throws_on_failure(): void
    {
        $api = $this->createApi([
            $this->failureResponse('Unexpected ERROR: Tech department has been notified!', 107015),
        ]);

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('Tech department has been notified');

        $api->changeTagDotUk('example.co.uk', 'DETAGGED');
    }

    /**
     * @param array<int,\GuzzleHttp\Psr7\Response|\Throwable> $responses
     */
    protected function createApi(array $responses): InternetBSApi
    {
        return new InternetBSApi($this->createClient($responses), new Configuration([
            'api_key' => 'testapi',
            'password' => 'testpass',
            'sandbox' => true,
        ]));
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

    /**
     * @param string[] $ips
     */
    protected function assertGlueRecord(GlueRecord $glueRecord, string $hostname, array $ips): void
    {
        $this->assertSame($hostname, $glueRecord->hostname);
        $this->assertSame($ips, $glueRecord->ips);
    }
}

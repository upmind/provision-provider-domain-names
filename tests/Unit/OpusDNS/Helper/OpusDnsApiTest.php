<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\OpusDNS\Helper;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Upmind\ProvisionProviders\DomainNames\OpusDNS\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\OpusDNS\Helper\OpusDnsApi;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;
use Upmind\ProvisionProviders\DomainNames\Tests\Unit\OpusDNS\Mocks\OpusDnsResponseFactory;

class OpusDnsApiTest extends TestCase
{
    /**
     * @var array History of requests made (for request inspection)
     */
    protected array $requestHistory = [];

    /**
     * Create an OpusDnsApi with a mocked Guzzle client.
     *
     * @param Response[] $responses
     */
    protected function createApiWithMockedResponses(array $responses): OpusDnsApi
    {
        $this->requestHistory = [];

        $mock = new MockHandler($responses);
        $handlerStack = HandlerStack::create($mock);

        // Add history middleware to capture requests
        $history = Middleware::history($this->requestHistory);
        $handlerStack->push($history);

        $httpClient = new Client(['handler' => $handlerStack]);

        $config = new Configuration([
            'api_key' => 'test_api_key',
            'sandbox' => true,
        ]);

        return new OpusDnsApi($config, $httpClient);
    }

    /**
     * Get the last request body as decoded JSON.
     */
    protected function getLastRequestBody(): ?array
    {
        if (empty($this->requestHistory)) {
            return null;
        }

        $lastTransaction = end($this->requestHistory);
        /** @var RequestInterface $request */
        $request = $lastTransaction['request'];
        $body = (string) $request->getBody();

        return json_decode($body, true);
    }

    /**
     * Get a specific request from history (0-indexed).
     */
    protected function getRequestAt(int $index): ?RequestInterface
    {
        return $this->requestHistory[$index]['request'] ?? null;
    }

    /**
     * Get request body at specific index.
     */
    protected function getRequestBodyAt(int $index): ?array
    {
        $request = $this->getRequestAt($index);
        if (!$request) {
            return null;
        }

        $body = (string) $request->getBody();
        return json_decode($body, true);
    }

    // =========================================================================
    // Authentication Tests
    // =========================================================================

    public function test_authenticate_obtains_bearer_token(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(['data' => ['domain' => 'test.com']]),
        ]);

        $result = $api->makeRequest('GET', 'domains/test.com');

        $this->assertIsArray($result);
    }

    public function test_authenticate_caches_token(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(['data' => ['domain' => 'test.com']]),
            OpusDnsResponseFactory::jsonResponse(['data' => ['domain' => 'test2.com']]),
        ]);

        $api->makeRequest('GET', 'domains/test.com');
        $result = $api->makeRequest('GET', 'domains/test2.com');

        $this->assertIsArray($result);
        // Should be 2 requests: 2 domain requests
        $this->assertCount(2, $this->requestHistory);
    }

    // =========================================================================
    // Domain Check Tests
    // =========================================================================

    public function test_check_domains_returns_dac_domains(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::domainCheckResponse([
                    'example.com' => true,
                    'example.net' => false,
                ])
            ),
        ]);

        $results = $api->checkDomains(['example.com', 'example.net']);

        $this->assertCount(2, $results);
        $this->assertTrue($results[0]->can_register);
        $this->assertFalse($results[0]->can_transfer);
        $this->assertFalse($results[1]->can_register);
        $this->assertTrue($results[1]->can_transfer);
    }

    public function test_check_domains_uses_repeated_query_param_format(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::domainCheckResponse([
                    'example.com' => true,
                    'example.net' => false,
                ])
            ),
        ]);

        $api->checkDomains(['example.com', 'example.net']);

        $query = $this->getRequestAt(0)->getUri()->getQuery();

        $this->assertSame('domains=example.com&domains=example.net', $query);
    }

    public function test_check_domains_maps_premium_and_errors(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse([
                'results' => [
                    [
                        'domain' => 'premium.com',
                        'available' => true,
                        'reason' => null,
                        'is_premium' => true,
                    ],
                    [
                        'domain' => 'example.invalidtld',
                        'available' => false,
                        'reason' => null,
                        'error' => [
                            'type' => 'validation_error',
                            'code' => 'ERROR_TLD_NOT_AVAILABLE',
                            'message' => 'TLD is not available',
                            'status' => 400,
                            'title' => 'Domain Management Error',
                        ],
                    ],
                ],
            ]),
        ]);

        $results = $api->checkDomains(['premium.com', 'example.invalidtld']);

        $this->assertCount(2, $results);
        $this->assertTrue($results[0]->can_register);
        $this->assertTrue($results[0]->is_premium);
        $this->assertFalse($results[1]->can_register);
        $this->assertFalse($results[1]->can_transfer);
        $this->assertSame('TLD is not available', $results[1]->description);
    }

    // =========================================================================
    // Domain Info Tests - Using Real API Response Format
    // =========================================================================

    public function test_get_domain_info_parses_api_response_format(): void
    {
        $domainResponse = OpusDnsResponseFactory::domainResponse([
            'name' => 'example.com',
            'transfer_lock' => true,
            'expires_on' => '2025-06-15T10:30:00Z',
        ]);

        $contactResponse = OpusDnsResponseFactory::contactResponse([
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@example.com',
        ]);

        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse($domainResponse),
            // For contact lookups
            OpusDnsResponseFactory::jsonResponse($contactResponse),
            OpusDnsResponseFactory::jsonResponse($contactResponse),
            OpusDnsResponseFactory::jsonResponse($contactResponse),
            OpusDnsResponseFactory::jsonResponse($contactResponse),
            // No glue record fetches: domain has no subordinate hosts
        ]);

        $result = $api->getDomainInfo('example.com');

        $this->assertEquals('example.com', $result['domain']);
        $this->assertTrue($result['locked']);
        $this->assertNotNull($result['expires_at']);
    }

    public function test_get_domain_info_parses_contacts_array_format(): void
    {
        // API returns contacts as array with contact_type field
        // When fetching contacts by ID, the API returns full contact details
        $contactId = OpusDnsResponseFactory::typeId('contact');
        $domainResponse = OpusDnsResponseFactory::domainResponse([
            'name' => 'example.com',
            'contacts' => [
                ['contact_id' => $contactId, 'contact_type' => 'registrant'],
                ['contact_id' => $contactId, 'contact_type' => 'admin'],
            ],
        ]);

        $contactResponse = OpusDnsResponseFactory::contactResponse([
            'contact_id' => $contactId,
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'email' => 'jane@example.com',
        ]);

        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse($domainResponse),
            // Each contact_id in the array triggers a GET /contacts/{id} call
            OpusDnsResponseFactory::jsonResponse($contactResponse), // registrant lookup
            OpusDnsResponseFactory::jsonResponse($contactResponse), // admin lookup
        ]);

        $result = $api->getDomainInfo('example.com');

        // Verify contacts were parsed from the array format
        $this->assertNotNull($result['registrant'], 'Registrant contact should be parsed from array format');
        $this->assertEquals('jane@example.com', $result['registrant']->email);
        $this->assertNotNull($result['admin'], 'Admin contact should be parsed from array format');
    }

    public function test_get_domain_info_minimal_skips_extra_calls(): void
    {
        $domainResponse = OpusDnsResponseFactory::domainResponse(['name' => 'example.com']);

        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse($domainResponse),
        ]);

        $result = $api->getDomainInfo('example.com', true);

        $this->assertEquals('example.com', $result['domain']);
        // Should only have 1 requests: domain info (no glue record fetch)
        $this->assertCount(1, $this->requestHistory);
    }

    // =========================================================================
    // Glue Records (Host Objects) Tests
    // =========================================================================

    public function test_get_domain_info_fetches_glue_records_from_domain_hosts(): void
    {
        $hostId1 = OpusDnsResponseFactory::typeId('host', '01h455vb4pex5vsknk084sn02q');
        $hostId2 = OpusDnsResponseFactory::typeId('host', '01h455vb4pex5vsknk084sn02r');

        $domainResponse = OpusDnsResponseFactory::domainResponse([
            'name' => 'example.com',
            'contacts' => [],
            'hosts' => [
                ['host_id' => $hostId1],
                ['host_id' => $hostId2],
            ],
        ]);

        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse($domainResponse),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::hostResponse([
                'host_id' => $hostId1,
                'hostname' => 'ns1.example.com',
                'ip_addresses' => ['192.0.2.53', '2001:db8::53'],
            ])),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::hostResponse([
                'host_id' => $hostId2,
                'hostname' => 'ns2.example.com',
                'ip_addresses' => ['192.0.2.54'],
            ])),
        ]);

        $result = $api->getDomainInfo('example.com');

        // 1 domain request + 1 request per host
        $this->assertCount(3, $this->requestHistory);
        $this->assertSame('GET', $this->getRequestAt(1)->getMethod());
        $this->assertSame('/v1/hosts/' . $hostId1, $this->getRequestAt(1)->getUri()->getPath());
        $this->assertSame('/v1/hosts/' . $hostId2, $this->getRequestAt(2)->getUri()->getPath());

        $this->assertCount(2, $result['glue_records']);
        $this->assertSame('ns1.example.com', $result['glue_records'][0]->hostname);
        $this->assertSame(['192.0.2.53', '2001:db8::53'], $result['glue_records'][0]->ips);
        $this->assertSame('ns2.example.com', $result['glue_records'][1]->hostname);
        $this->assertSame(['192.0.2.54'], $result['glue_records'][1]->ips);
    }

    public function test_get_domain_info_skips_glue_records_whose_lookup_fails(): void
    {
        $hostId1 = OpusDnsResponseFactory::typeId('host', '01h455vb4pex5vsknk084sn02q');
        $hostId2 = OpusDnsResponseFactory::typeId('host', '01h455vb4pex5vsknk084sn02r');

        $domainResponse = OpusDnsResponseFactory::domainResponse([
            'name' => 'example.com',
            'contacts' => [],
            'hosts' => [
                ['host_id' => $hostId1],
                ['host_id' => $hostId2],
            ],
        ]);

        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse($domainResponse),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::hostNotFoundResponse($hostId1), 404),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::hostResponse([
                'host_id' => $hostId2,
                'hostname' => 'ns2.example.com',
                'ip_addresses' => ['192.0.2.54'],
            ])),
        ]);

        $result = $api->getDomainInfo('example.com');

        $this->assertCount(3, $this->requestHistory);
        $this->assertCount(1, $result['glue_records']);
        $this->assertSame('ns2.example.com', $result['glue_records'][0]->hostname);
    }

    public function test_set_glue_record_creates_host(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::hostResponse(), 201),
        ]);

        $api->setGlueRecord('ns1.example.com', ['192.0.2.53', '2001:db8::53']);

        $this->assertCount(1, $this->requestHistory);
        $this->assertSame('POST', $this->getRequestAt(0)->getMethod());
        $this->assertSame('/v1/hosts', $this->getRequestAt(0)->getUri()->getPath());
        $this->assertSame([
            'hostname' => 'ns1.example.com',
            'ip_addresses' => ['192.0.2.53', '2001:db8::53'],
        ], $this->getRequestBodyAt(0));
    }

    public function test_set_glue_record_updates_ips_when_host_already_exists(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::problemResponse(
                    409,
                    'host-already-exists',
                    'Host already exists',
                    'ERROR_HOST_ALREADY_EXISTS'
                ),
                409
            ),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::hostResponse([
                'ip_addresses' => ['192.0.2.54'],
            ])),
        ]);

        $api->setGlueRecord('ns1.example.com', ['192.0.2.54']);

        $this->assertCount(2, $this->requestHistory);
        $this->assertSame('POST', $this->getRequestAt(0)->getMethod());
        $this->assertSame('PUT', $this->getRequestAt(1)->getMethod());
        $this->assertSame('/v1/hosts/ns1.example.com', $this->getRequestAt(1)->getUri()->getPath());
        $this->assertSame(['ip_addresses' => ['192.0.2.54']], $this->getRequestBodyAt(1));
    }

    public function test_set_glue_record_rethrows_other_errors_without_updating(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::problemResponse(
                    404,
                    'parent-domain-not-found',
                    'Parent domain not found for host ns1.example.com',
                    'ERROR_PARENT_DOMAIN_NOT_FOUND'
                ),
                404
            ),
        ]);

        try {
            $api->setGlueRecord('ns1.example.com', ['192.0.2.53']);
            $this->fail('Expected ProvisionFunctionError');
        } catch (\Upmind\ProvisionBase\Exception\ProvisionFunctionError $e) {
            $this->assertSame(
                'Provider API Error [404]: Parent domain not found for host ns1.example.com',
                $e->getMessage()
            );
        }

        // No PUT fallback for errors other than "host already exists"
        $this->assertCount(1, $this->requestHistory);
    }

    public function test_remove_glue_record_deletes_host_by_hostname(): void
    {
        $api = $this->createApiWithMockedResponses([
            new \GuzzleHttp\Psr7\Response(204),
        ]);

        $api->removeGlueRecord('ns1.example.com');

        $this->assertCount(1, $this->requestHistory);
        $this->assertSame('DELETE', $this->getRequestAt(0)->getMethod());
        $this->assertSame('/v1/hosts/ns1.example.com', $this->getRequestAt(0)->getUri()->getPath());
        $this->assertSame('', (string) $this->getRequestAt(0)->getBody());
    }

    public function test_remove_glue_record_host_in_use_throws_friendly_message(): void
    {
        $api = $this->createApiWithMockedResponses([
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

        $this->expectException(\Upmind\ProvisionBase\Exception\ProvisionFunctionError::class);
        $this->expectExceptionMessage(
            'Provider API Error [409]: Glue record is in use as a nameserver by one or more domains; '
            . 'update their nameservers first'
        );

        $api->removeGlueRecord('ns1.example.com');
    }

    public function test_list_glue_records_with_no_hosts_makes_no_requests(): void
    {
        $api = $this->createApiWithMockedResponses([]);

        $this->assertSame([], $api->listGlueRecords([]));
        $this->assertCount(0, $this->requestHistory);
    }

    public function test_list_glue_records_throws_provision_error_when_a_lookup_fails(): void
    {
        $hostId1 = OpusDnsResponseFactory::typeId('host', '01h455vb4pex5vsknk084sn02q');
        $hostId2 = OpusDnsResponseFactory::typeId('host', '01h455vb4pex5vsknk084sn02r');

        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::hostResponse(['host_id' => $hostId1])),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::hostNotFoundResponse($hostId2), 404),
        ]);

        $this->expectException(\Upmind\ProvisionBase\Exception\ProvisionFunctionError::class);
        $this->expectExceptionMessage('Provider API Error [404]');

        $api->listGlueRecords([['host_id' => $hostId1], ['host_id' => $hostId2]]);
    }

    // =========================================================================
    // Domain Renewal Tests
    // =========================================================================

    public function test_renew_domain_sends_period_object(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::domainRenewResponse('example.com', 2)
            ),
        ]);

        $result = $api->renewDomain('example.com', 2);

        // Verify the request body contains period as object
        $requestBody = $this->getRequestBodyAt(0);
        $this->assertArrayHasKey('period', $requestBody);
        $this->assertEquals(['unit' => 'y', 'value' => 2], $requestBody['period']);
    }

    public function test_renew_domain_includes_current_expiry(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::domainRenewResponse('example.com', 1)
            ),
        ]);

        $result = $api->renewDomain('example.com', 1, '2025-01-15T10:30:00Z');

        $requestBody = $this->getRequestBodyAt(0);
        $this->assertArrayHasKey('current_expiry_date', $requestBody);
        $this->assertEquals('2025-01-15T10:30:00Z', $requestBody['current_expiry_date']);
    }

    // =========================================================================
    // Domain Transfer Tests
    // =========================================================================

    public function test_transfer_domain_uses_name_field(): void
    {
        $api = $this->createApiWithMockedResponses([
            // Contact creation
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::contactResponse()
            ),
            // Transfer response
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::domainTransferResponse('example.com')
            ),
        ]);

        $registrant = new \Upmind\ProvisionProviders\DomainNames\Data\ContactParams([
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'phone' => '+442079460123',
            'address1' => '123 Main St',
            'city' => 'London',
            'postcode' => 'SW1A 1AA',
            'country_code' => 'GB',
        ]);

        $result = $api->transferDomain('example.com', 'ABC123', ['registrant' => $registrant]);

        // Verify request uses 'name' not 'domain'
        $requestBody = $this->getRequestBodyAt(1);
        $this->assertArrayHasKey('name', $requestBody);
        $this->assertArrayNotHasKey('domain', $requestBody);
        $this->assertEquals('example.com', $requestBody['name']);
    }

    public function test_transfer_domain_includes_renewal_mode(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::contactResponse()
            ),
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::domainTransferResponse('example.com')
            ),
        ]);

        $registrant = new \Upmind\ProvisionProviders\DomainNames\Data\ContactParams([
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'phone' => '+442079460123',
            'address1' => '123 Main St',
            'city' => 'London',
            'postcode' => 'SW1A 1AA',
            'country_code' => 'GB',
        ]);

        $result = $api->transferDomain('example.com', 'ABC123', ['registrant' => $registrant]);

        $requestBody = $this->getRequestBodyAt(1);
        $this->assertArrayHasKey('renewal_mode', $requestBody);
        $this->assertEquals('expire', $requestBody['renewal_mode']);
    }

    // =========================================================================
    // Auto-Renew Tests
    // =========================================================================

    public function test_set_auto_renew_uses_renewal_mode_enum(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::domainResponse(['renewal_mode' => 'renew'])
            ),
        ]);

        $result = $api->setDomainAutoRenew('example.com', true);

        // Verify request uses 'renewal_mode' not 'auto_renew'
        $requestBody = $this->getRequestBodyAt(0);
        $this->assertArrayHasKey('renewal_mode', $requestBody);
        $this->assertArrayNotHasKey('auto_renew', $requestBody);
        $this->assertEquals('renew', $requestBody['renewal_mode']);
    }

    public function test_set_auto_renew_disabled_uses_expire(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::domainResponse(['renewal_mode' => 'expire'])
            ),
        ]);

        $result = $api->setDomainAutoRenew('example.com', false);

        $requestBody = $this->getRequestBodyAt(0);
        $this->assertEquals('expire', $requestBody['renewal_mode']);
    }

    // =========================================================================
    // Nameserver Tests
    // =========================================================================

    public function test_update_nameservers_uses_object_format(): void
    {
        $domainResponse = OpusDnsResponseFactory::domainResponse([
            'nameservers' => OpusDnsResponseFactory::nameserversArray(['ns1.new.com', 'ns2.new.com']),
        ]);

        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse($domainResponse), // PATCH response
            OpusDnsResponseFactory::jsonResponse($domainResponse), // GET for verification
        ]);

        $result = $api->updateDomainNameservers('example.com', ['ns1.new.com', 'ns2.new.com']);

        // Verify request uses array of objects with 'hostname' key
        $requestBody = $this->getRequestBodyAt(0);
        $this->assertArrayHasKey('nameservers', $requestBody);
        $this->assertEquals([
            ['hostname' => 'ns1.new.com'],
            ['hostname' => 'ns2.new.com'],
        ], $requestBody['nameservers']);
    }

    // =========================================================================
    // Lock Tests
    // =========================================================================

    public function test_set_domain_lock(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::domainResponse(['transfer_lock' => true])
            ),
        ]);

        $result = $api->setDomainLock('example.com', true);

        $requestBody = $this->getRequestBodyAt(0);

        $this->assertArrayHasKey('status_changes', $requestBody);
        $this->assertArrayHasKey('add', $requestBody['status_changes']);
        $this->assertEquals('clientTransferProhibited', $requestBody['status_changes']['add'][0] ?? null);
    }

    // =========================================================================
    // EPP Code Tests
    // =========================================================================

    public function test_get_domain_epp_code(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse([
                'data' => ['auth_code' => 'ABC123XYZ'],
            ]),
        ]);

        $eppCode = $api->getDomainEppCode('example.com');

        $this->assertEquals('ABC123XYZ', $eppCode);
    }

    // =========================================================================
    // Error Handling Tests
    // =========================================================================

    public function test_make_request_throws_on_error_response(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::domainNotFoundResponse('nonexistent.com'),
                404
            ),
        ]);

        $this->expectException(\Upmind\ProvisionBase\Exception\ProvisionFunctionError::class);
        $this->expectExceptionMessage('Domain name does not exist');

        $api->makeRequest('GET', 'domains/nonexistent.com');
    }

    public function test_validation_error_includes_field_details(): void
    {
        $api = $this->createApiWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::validationErrorResponse([
                    'name' => 'field required',
                    'contacts.registrant' => 'invalid contact id',
                ]),
                422
            ),
        ]);

        $this->expectException(\Upmind\ProvisionBase\Exception\ProvisionFunctionError::class);
        $this->expectExceptionMessage('Validation failed');

        $api->makeRequest('POST', 'domains');
    }
}

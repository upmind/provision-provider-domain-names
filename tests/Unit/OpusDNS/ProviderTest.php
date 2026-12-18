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
use Upmind\ProvisionProviders\DomainNames\Data\RegisterDomainParams;
use Upmind\ProvisionProviders\DomainNames\Data\RemoveGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\SetGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\TransferParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateContactParams;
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

    public function test_set_glue_record_scopes_hostname_and_returns_glue_records(): void
    {
        $hostId = OpusDnsResponseFactory::typeId('host', '01h455vb4pex5vsknk084sn02q');
        $domain = OpusDnsResponseFactory::domainResponse(['name' => 'example.com', 'hosts' => [['host_id' => $hostId]]]);

        $provider = $this->createProviderWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::hostResponse(), 201), // POST host
            OpusDnsResponseFactory::jsonResponse($domain), // domain hosts
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::hostResponse([ // host lookup
                'host_id' => $hostId,
                'hostname' => 'ns1.example.com',
                'ip_addresses' => ['192.0.2.53', '2001:db8::53'],
            ])),
        ]);

        $result = $provider->setGlueRecord(SetGlueRecordParams::create([
            'sld' => 'example',
            'tld' => 'com',
            'hostname' => 'NS1',
            'ip_1' => '192.0.2.53',
            'ip_2' => '2001:db8::53',
            'ip_3' => '192.0.2.53', // duplicate is dropped
        ]));

        $this->assertSame([
            'POST /v1/hosts',
            'GET /v1/domains/example.com',
            'GET /v1/hosts/' . $hostId,
        ], $this->getRequestLines());

        $this->assertSame([
            'hostname' => 'ns1.example.com',
            'ip_addresses' => ['192.0.2.53', '2001:db8::53'],
        ], json_decode((string) $this->requestHistory[0]['request']->getBody(), true));

        $this->assertCount(1, $result->glue_records);
        $this->assertSame('ns1.example.com', $result->glue_records[0]->hostname);
        $this->assertSame('Glue record ns1.example.com set', $result->getMessage());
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

    public function test_remove_glue_record_strips_trailing_dot_from_fqdn_hostname(): void
    {
        $domain = OpusDnsResponseFactory::domainResponse(['name' => 'example.com', 'hosts' => []]);

        $provider = $this->createProviderWithMockedResponses([
            new Response(204), // DELETE host
            OpusDnsResponseFactory::jsonResponse($domain), // remaining glue records
        ]);

        $provider->removeGlueRecord($this->removeGlueRecordParams('NS1.Example.com.'));

        $this->assertSame([
            'DELETE /v1/hosts/ns1.example.com',
            'GET /v1/domains/example.com',
        ], $this->getRequestLines());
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

    public function test_register_si_sends_tech_contact_without_organisation(): void
    {
        $provider = $this->createProviderWithMockedResponses($this->registerResponses('example.si'));

        $provider->register(RegisterDomainParams::create($this->registerParams('si')));

        $this->assertSame('Example Ltd', $this->getRequestBodyAt(0)['org']);
        $this->assertArrayNotHasKey('org', $this->getRequestBodyAt(2));
        $this->assertSame('Jane', $this->getRequestBodyAt(2)['first_name']);
        $this->assertSame('Smith', $this->getRequestBodyAt(2)['last_name']);
    }

    public function test_register_si_tech_fallback_to_registrant_keeps_registrant_organisation(): void
    {
        $provider = $this->createProviderWithMockedResponses($this->registerResponses('example.si'));

        $params = $this->registerParams('si');
        $params['tech'] = ['id' => 'existing-tech-handle'];

        $provider->register(RegisterDomainParams::create($params));

        $this->assertSame('Example Ltd', $this->getRequestBodyAt(0)['org']);
        $this->assertArrayNotHasKey('org', $this->getRequestBodyAt(2));
    }

    public function test_register_com_sends_tech_contact_with_organisation(): void
    {
        $provider = $this->createProviderWithMockedResponses($this->registerResponses('example.com'));

        $provider->register(RegisterDomainParams::create($this->registerParams('com')));

        $this->assertSame('Example Ltd', $this->getRequestBodyAt(2)['org']);
    }

    public function test_transfer_si_sends_tech_contact_without_organisation(): void
    {
        $provider = $this->createProviderWithMockedResponses([
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::domainNotFoundResponse('example.si'), 404),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::contactResponse()),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::contactResponse()),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::contactResponse()),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::contactResponse()),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::domainTransferResponse('example.si')),
        ]);

        $params = $this->registerParams('si');
        unset($params['renew_years'], $params['nameservers']);
        $params['epp_code'] = 'ABC123456';

        try {
            $provider->transfer(TransferParams::create($params));
            $this->fail('Expected ProvisionFunctionError');
        } catch (ProvisionFunctionError $e) {
            $this->assertStringContainsString('successfully created', $e->getMessage());
        }

        $this->assertSame('Example Ltd', $this->getRequestBodyAt(1)['org']);
        $this->assertArrayNotHasKey('org', $this->getRequestBodyAt(3));
    }

    public function test_update_tech_contact_si_sends_contact_without_organisation(): void
    {
        $provider = $this->createProviderWithMockedResponses($this->updateContactResponses('example.si'));

        $provider->updateContact($this->updateContactParams('si', 'tech'));

        $this->assertArrayNotHasKey('org', $this->getRequestBodyAt(1));
    }

    public function test_update_admin_contact_si_sends_contact_with_organisation(): void
    {
        $provider = $this->createProviderWithMockedResponses($this->updateContactResponses('example.si'));

        $provider->updateContact($this->updateContactParams('si', 'admin'));

        $this->assertSame('Example Ltd', $this->getRequestBodyAt(1)['org']);
    }

    /**
     * @return Response[] Domain data, contact creation, domain update, domain info.
     */
    protected function updateContactResponses(string $domainName): array
    {
        return [
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::domainResponse(['name' => $domainName])),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::contactResponse()),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::domainResponse(['name' => $domainName])),
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::domainResponse(['name' => $domainName, 'contacts' => []])
            ),
        ];
    }

    protected function updateContactParams(string $tld, string $contactType): UpdateContactParams
    {
        return UpdateContactParams::create([
            'sld' => 'example',
            'tld' => $tld,
            'contact' => $this->registerParams($tld)['tech']['register'],
            'contact_type' => $contactType,
        ]);
    }

    /**
     * @return Response[] Contact creation (registrant, admin, tech, billing), registration, domain info.
     */
    protected function registerResponses(string $domainName): array
    {
        return [
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::contactResponse()),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::contactResponse()),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::contactResponse()),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::contactResponse()),
            OpusDnsResponseFactory::jsonResponse(OpusDnsResponseFactory::domainResponse(['name' => $domainName])),
            OpusDnsResponseFactory::jsonResponse(
                OpusDnsResponseFactory::domainResponse(['name' => $domainName, 'contacts' => []])
            ),
        ];
    }

    /**
     * Register params where every contact is a company with a named person.
     */
    protected function registerParams(string $tld): array
    {
        $contact = ['register' => [
            'name' => 'Jane Smith',
            'organisation' => 'Example Ltd',
            'email' => 'jane@example.com',
            'phone' => '+442071234567',
            'address1' => '1 Example Street',
            'city' => 'London',
            'postcode' => 'SW1A 1AA',
            'country_code' => 'GB',
        ]];

        return [
            'sld' => 'example',
            'tld' => $tld,
            'renew_years' => 1,
            'registrant' => $contact,
            'admin' => $contact,
            'tech' => $contact,
            'billing' => $contact,
            'nameservers' => [
                'ns1' => ['host' => 'ns1.example.com'],
                'ns2' => ['host' => 'ns2.example.com'],
            ],
        ];
    }

    protected function getRequestBodyAt(int $index): array
    {
        return json_decode((string) $this->requestHistory[$index]['request']->getBody(), true);
    }
}

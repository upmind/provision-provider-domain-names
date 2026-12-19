<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\RealtimeRegister\Helper;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Upmind\ProvisionProviders\DomainNames\Data\ContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\Enums\ContactType;
use Upmind\ProvisionProviders\DomainNames\RealtimeRegister\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\RealtimeRegister\Helper\RealtimeRegisterApi;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;

class RealtimeRegisterApiContactOrganisationTest extends TestCase
{
    /**
     * @var array History of requests made (for request inspection)
     */
    protected array $requestHistory = [];

    public function test_create_contact_sends_organisation_when_set(): void
    {
        $this->createApi([new Response(201)])->createContact($this->contactParams('Example Ltd'));

        $this->assertSame('Example Ltd', $this->getRequestBodyAt(0)['organization'] ?? null);
    }

    public function test_create_contact_omits_organisation_when_empty(): void
    {
        $this->createApi([new Response(201)])->createContact($this->contactParams(null));

        $this->assertArrayNotHasKey('organization', $this->getRequestBodyAt(0));
    }

    public function test_update_tech_contact_si_omits_organisation(): void
    {
        $this->createApi($this->updateContactResponses())
            ->updateDomainContact('example.si', $this->contactParams('Example Ltd'), ContactType::TECH());

        $body = $this->getRequestBodyAt(0);
        $this->assertArrayNotHasKey('organization', $body);
        $this->assertSame('Jane Smith', $body['name']);
    }

    public function test_update_admin_contact_si_sends_organisation(): void
    {
        $this->createApi($this->updateContactResponses('ADMIN'))
            ->updateDomainContact('example.si', $this->contactParams('Example Ltd'), ContactType::ADMIN());

        $this->assertSame('Example Ltd', $this->getRequestBodyAt(0)['organization'] ?? null);
    }

    /**
     * @param Response[] $responses
     */
    protected function createApi(array $responses): RealtimeRegisterApi
    {
        $this->requestHistory = [];

        $handlerStack = HandlerStack::create(new MockHandler($responses));
        $handlerStack->push(Middleware::history($this->requestHistory));

        return new RealtimeRegisterApi(
            new Client(['handler' => $handlerStack]),
            new Configuration(['customer' => 'test_customer', 'api_key' => 'test_api_key'])
        );
    }

    /**
     * @return Response[] Contact creation, domain update, domain info, updated contact, registrant.
     */
    protected function updateContactResponses(string $role = 'TECH'): array
    {
        $contact = json_encode([
            'name' => 'Jane Smith',
            'addressLine' => ['1 Example Street'],
            'city' => 'London',
            'postalCode' => 'SW1A 1AA',
            'country' => 'GB',
            'email' => 'jane@example.com',
            'voice' => '+44.7700900123',
        ]);

        return [
            new Response(201),
            new Response(200),
            new Response(200, [], json_encode([
                'domainName' => 'example.si',
                'status' => ['OK'],
                'registrant' => 'registrant-handle',
                'contacts' => [['role' => $role, 'handle' => 'contact-handle']],
            ])),
            new Response(200, [], $contact),
            new Response(200, [], $contact),
        ];
    }

    protected function contactParams(?string $organisation): ContactParams
    {
        return ContactParams::create(array_filter([
            'name' => 'Jane Smith',
            'organisation' => $organisation,
            'email' => 'jane@example.com',
            'phone' => '+44.7700900123',
            'address1' => '1 Example Street',
            'city' => 'London',
            'postcode' => 'SW1A 1AA',
            'country_code' => 'GB',
        ]));
    }

    protected function getRequestBodyAt(int $index): array
    {
        return json_decode((string) $this->requestHistory[$index]['request']->getBody(), true);
    }
}

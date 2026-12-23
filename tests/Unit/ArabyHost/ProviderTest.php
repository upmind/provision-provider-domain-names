<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\ArabyHost;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use ReflectionProperty;
use Throwable;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionProviders\DomainNames\ArabyHost\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\ArabyHost\Helper\ArabyHostApi;
use Upmind\ProvisionProviders\DomainNames\ArabyHost\Provider;
use Upmind\ProvisionProviders\DomainNames\Data\AutoRenewParams;
use Upmind\ProvisionProviders\DomainNames\Data\DacParams;
use Upmind\ProvisionProviders\DomainNames\Data\DomainInfoParams;
use Upmind\ProvisionProviders\DomainNames\Data\DomainResult;
use Upmind\ProvisionProviders\DomainNames\Data\EppParams;
use Upmind\ProvisionProviders\DomainNames\Data\LockParams;
use Upmind\ProvisionProviders\DomainNames\Data\RegisterDomainParams;
use Upmind\ProvisionProviders\DomainNames\Data\RenewParams;
use Upmind\ProvisionProviders\DomainNames\Data\StatusResult;
use Upmind\ProvisionProviders\DomainNames\Data\TransferParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateDomainContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateNameserversParams;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;

class ProviderTest extends TestCase
{
    private const NAME = ['sld' => 'example', 'tld' => 'com'];

    private const CONTACT = [
        'name' => 'Test Owner',
        'email' => 'owner@example.com',
        'phone' => '+201001234567',
        'address1' => '1 Test Street',
        'city' => 'Cairo',
        'postcode' => '11511',
        'country_code' => 'EG',
    ];

    /** @var mixed[] */
    private array $history = [];

    public function test_availability_check_reports_each_reason(): void
    {
        $provider = $this->provider([$this->data([
            ['domain' => 'example.com', 'available' => false, 'premium' => false, 'reason' => 'not_available'],
            ['domain' => 'example.net', 'available' => true, 'premium' => false, 'reason' => null],
            ['domain' => 'example.org', 'available' => null, 'premium' => false, 'reason' => 'try_again'],
        ])]);

        $domains = $provider->domainAvailabilityCheck(DacParams::create([
            'sld' => 'example',
            'tlds' => ['com', '.net', 'org', 'shop'],
        ]))->domains;

        $this->assertSame(
            [
                ['example.com', false, true],
                ['example.net', true, false],
                ['example.org', false, false],
                ['example.shop', false, false],
            ],
            array_map(static fn ($domain) => [$domain->domain, $domain->can_register, $domain->can_transfer], $domains)
        );
        $this->assertSame('POST /api/partner/v1/domains/check', $this->requestLine(0));
        $this->assertSame(
            ['example.com', 'example.net', 'example.org', 'example.shop'],
            $this->requestBody(0)['domains']
        );
    }

    public function test_register_sends_the_registrant_and_returns_the_domain(): void
    {
        $provider = $this->provider([
            $this->placed('register', 'done', 'active'),
            $this->data($this->domain()),
            $this->data($this->contact()),
        ]);

        $result = $provider->register($this->registerParams());

        $this->assertSame('example.com', $result->domain);
        $this->assertSame('2027-12-23 00:00:00', $result->expires_at);
        $this->assertTrue($result->locked);
        $this->assertTrue($result->whois_privacy);
        $this->assertFalse($result->auto_renew);
        $this->assertSame('ns1.example.net', $result->ns->ns1->host);
        $this->assertSame('+201001234567', $result->registrant->phone);
        $this->assertNull($result->operation_status);

        $body = $this->requestBody(0);
        $this->assertSame('POST /api/partner/v1/domains', $this->requestLine(0));
        $this->assertSame(['ns1.example.net', 'ns2.example.net'], $body['nameservers']);
        $this->assertTrue($body['privacy']);
        $this->assertStringEndsWith('-1', $body['request_id']);
        $this->assertSame([
            'name' => 'Test Owner',
            'email' => 'owner@example.com',
            'phone_cc' => '+20',
            'phone' => '1001234567',
            'address' => '1 Test Street',
            'city' => 'Cairo',
            'zip' => '11511',
            'country' => 'EG',
        ], $body['contact']);
    }

    public function test_register_repeats_the_same_order_when_no_answer_arrives(): void
    {
        $provider = $this->provider([
            new ConnectException('Timed out', new Request('POST', 'domains')),
            $this->placed('register', 'done', 'active'),
            $this->data($this->domain()),
            $this->data($this->contact()),
        ]);

        $provider->register($this->registerParams());

        $this->assertSame($this->requestBody(0)['request_id'], $this->requestBody(1)['request_id']);
    }

    public function test_register_uses_a_new_order_after_a_failed_one(): void
    {
        $provider = $this->provider([
            $this->error(409, 'order_failed'),
            $this->placed('register', 'done', 'active'),
            $this->data($this->domain()),
            $this->data($this->contact()),
        ]);

        $provider->register($this->registerParams());

        $this->assertStringEndsWith('-1', $this->requestBody(0)['request_id']);
        $this->assertStringEndsWith('-2', $this->requestBody(1)['request_id']);
    }

    public function test_register_uses_a_new_order_for_a_domain_that_left_the_account(): void
    {
        $provider = $this->provider([
            $this->placed('register', 'done', 'gone'),
            $this->placed('register', 'done', 'active'),
            $this->data($this->domain()),
            $this->data($this->contact()),
        ]);

        $provider->register($this->registerParams());

        $this->assertStringEndsWith('-2', $this->requestBody(1)['request_id']);
    }

    public function test_two_customers_never_share_an_order(): void
    {
        $provider = $this->provider([$this->error(409, 'taken'), $this->error(409, 'taken')]);

        foreach (['owner@example.com', 'other@example.com'] as $email) {
            $this->assertFails(
                'Domain is already in the registrar account',
                fn () => $provider->register($this->registerParams(['email' => $email]))
            );
        }

        $this->assertNotSame($this->requestBody(0)['request_id'], $this->requestBody(1)['request_id']);
    }

    public function test_pending_registration_is_in_progress(): void
    {
        $provider = $this->provider([$this->placed('register', 'pending', 'registering', 202)]);

        $result = $provider->register($this->registerParams());

        $this->assertSame(DomainResult::OPERATION_IN_PROGRESS, $result->operation_status);
        $this->assertNull($result->expires_at);
    }

    public function test_account_problems_are_not_shown_to_customers(): void
    {
        $provider = $this->provider([$this->error(402, 'insufficient_balance', ['balance' => '1.00'])]);

        $error = $this->assertFails(
            'Registrar cannot process the request, please try again later',
            fn () => $provider->register($this->registerParams())
        );

        $this->assertSame('insufficient_balance', $error->getData()['error_code']);
        $this->assertSame('1.00', $error->getDebug()['error']['balance']);
    }

    public function test_transfer_starts_then_reports_progress_then_succeeds(): void
    {
        $provider = $this->provider([
            $this->error(404, 'domain_not_found'),
            $this->placed('transfer', 'done', 'transfer_pending', 202),
            $this->data($this->domain(['status' => 'transfer_pending'])),
            $this->data($this->domain()),
            $this->data($this->domain()),
            $this->data($this->contact()),
        ]);
        $params = TransferParams::create(self::NAME + [
            'epp_code' => 'abc123',
            'renew_years' => 1,
            'registrant' => ['register' => self::CONTACT],
        ]);

        $this->assertFails('Domain transfer started', fn () => $provider->transfer($params));
        $this->assertSame('POST /api/partner/v1/domains/transfer', $this->requestLine(1));
        $this->assertSame('abc123', $this->requestBody(1)['auth_code']);

        $this->assertFails('Domain transfer is in progress', fn () => $provider->transfer($params));

        $this->assertSame('example.com', $provider->transfer($params)->domain);
    }

    public function test_renew_returns_the_new_expiry_date(): void
    {
        $provider = $this->provider([
            $this->data($this->domain()),
            $this->placed('renew', 'done', 'active'),
            $this->data($this->domain(['expires_at' => '2029-12-23'])),
            $this->data($this->contact()),
        ]);

        $result = $provider->renew(RenewParams::create(self::NAME + ['renew_years' => 2]));

        $this->assertSame('2029-12-23 00:00:00', $result->expires_at);
        $this->assertSame('POST /api/partner/v1/domains/example.com/renew', $this->requestLine(1));
        $this->assertSame(2, $this->requestBody(1)['years']);
    }

    public function test_pending_renewal_is_not_an_error(): void
    {
        $provider = $this->provider([
            $this->data($this->domain()),
            $this->placed('renew', 'pending', 'active', 202),
            $this->data($this->domain()),
            $this->data($this->contact()),
        ]);

        $result = $provider->renew(RenewParams::create(self::NAME + ['renew_years' => 1]));

        $this->assertSame(DomainResult::OPERATION_IN_PROGRESS, $result->operation_status);
    }

    public function test_update_registrant_contact(): void
    {
        $provider = $this->provider([$this->data([])]);

        $result = $provider->updateRegistrantContact(UpdateDomainContactParams::create(self::NAME + [
            'contact' => ['city' => 'Giza'] + self::CONTACT,
        ]));

        $this->assertSame('PUT /api/partner/v1/domains/example.com/contact', $this->requestLine(0));
        $this->assertSame('Giza', $this->requestBody(0)['contact']['city']);
        $this->assertSame('Giza', $result->city);
    }

    public function test_only_the_registrant_contact_can_be_updated(): void
    {
        $provider = $this->provider([]);

        $this->assertFails('Operation not supported', fn () => $provider->updateContact(
            UpdateContactParams::create(self::NAME + ['contact' => self::CONTACT, 'contact_type' => 'tech'])
        ));
    }

    public function test_update_nameservers(): void
    {
        $provider = $this->provider([
            $this->data([]),
            $this->data($this->domain(['nameservers' => ['ns3.example.net', 'ns4.example.net']])),
        ]);

        $result = $provider->updateNameservers(UpdateNameserversParams::create(self::NAME + [
            'ns1' => ['host' => 'ns3.example.net'],
            'ns2' => ['host' => 'ns4.example.net'],
        ]));

        $this->assertSame(['ns3.example.net', 'ns4.example.net'], $this->requestBody(0)['nameservers']);
        $this->assertSame('ns4.example.net', $result->ns2->host);
    }

    public function test_lock_unlock_and_epp_code(): void
    {
        $code = $this->data(['auth_code' => 'xyz789']);
        $provider = $this->provider([
            $this->data([]),
            $this->data($this->domain()),
            $this->data($this->contact()),
            $code,
            $this->data($this->domain(['locked' => false])),
            $this->data($this->contact()),
            $code,
        ]);

        $this->assertTrue($provider->setLock(LockParams::create(self::NAME + ['lock' => true]))->locked);
        $this->assertSame('POST /api/partner/v1/domains/example.com/lock', $this->requestLine(0));
        $this->assertFalse($provider->setLock(LockParams::create(self::NAME + ['lock' => false]))->locked);
        $this->assertSame('xyz789', $provider->getEppCode(EppParams::create(self::NAME))->epp_code);
    }

    public function test_auto_renew_can_only_be_off(): void
    {
        $provider = $this->provider([$this->data($this->domain()), $this->data($this->contact())]);

        $this->assertFalse($provider->setAutoRenew(AutoRenewParams::create(self::NAME + ['auto_renew' => false]))->auto_renew);
        $this->assertFails(
            'Operation not supported',
            fn () => $provider->setAutoRenew(AutoRenewParams::create(self::NAME + ['auto_renew' => true]))
        );
    }

    public function test_status(): void
    {
        $provider = $this->provider([
            $this->data($this->domain()),
            $this->data($this->domain(['status' => 'expired', 'expires_at' => '2026-12-01'])),
            $this->data($this->domain(['status' => 'registering', 'expires_at' => null])),
            $this->error(404, 'domain_not_found'),
        ]);
        $params = DomainInfoParams::create(self::NAME);

        $this->assertSame(StatusResult::STATUS_ACTIVE, $provider->getStatus($params)->status);
        $this->assertSame(StatusResult::STATUS_EXPIRED, $provider->getStatus($params)->status);
        $this->assertSame(StatusResult::STATUS_UNKNOWN, $provider->getStatus($params)->status);
        $this->assertSame(StatusResult::STATUS_CANCELLED, $provider->getStatus($params)->status);
    }

    public function test_info_of_a_domain_without_contact_details(): void
    {
        $provider = $this->provider([
            $this->data($this->domain(['nameservers' => []])),
            $this->error(404, 'contact_unknown'),
        ]);

        $result = $provider->getInfo(DomainInfoParams::create(self::NAME));

        $this->assertNull($result->registrant);
        $this->assertNull($result->ns->ns1);
    }

    public function test_an_answer_that_is_not_json_is_an_error(): void
    {
        $provider = $this->provider([new Response(502, [], '<html>Bad gateway</html>')]);

        $error = $this->assertFails(
            'Registrar cannot process the request, please try again later',
            fn () => $provider->getInfo(DomainInfoParams::create(self::NAME))
        );

        $this->assertSame(502, $error->getDebug()['error']['status_code']);
    }

    /**
     * @param array<int,Response|Throwable> $responses
     */
    private function provider(array $responses): Provider
    {
        $this->history = [];
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($this->history));

        $provider = new Provider(new Configuration(['api_key' => 'ahdp_test']));

        $api = new ReflectionProperty(Provider::class, 'api');
        $api->setAccessible(true);
        $api->setValue($provider, new ArabyHostApi(new Client([
            'handler' => $handler,
            'base_uri' => 'https://panel.arabyhost.com/api/partner/v1/',
        ])));

        return $provider;
    }

    private function assertFails(string $message, callable $call): ProvisionFunctionError
    {
        try {
            $call();
        } catch (ProvisionFunctionError $e) {
            $this->assertSame($message, $e->getMessage());

            return $e;
        }

        $this->fail('Expected error: ' . $message);
    }

    /**
     * @param mixed[] $changes
     */
    private function registerParams(array $changes = []): RegisterDomainParams
    {
        $contact = ['register' => $changes + self::CONTACT];

        return RegisterDomainParams::create(self::NAME + [
            'renew_years' => 1,
            'registrant' => $contact,
            'billing' => $contact,
            'tech' => $contact,
            'admin' => $contact,
            'nameservers' => ['ns1' => ['host' => 'ns1.example.net'], 'ns2' => ['host' => 'ns2.example.net']],
        ]);
    }

    /**
     * @param mixed[] $data
     */
    private function data(array $data, int $status = 200): Response
    {
        return new Response($status, [], (string) json_encode(['data' => $data]));
    }

    /**
     * @param mixed[] $details
     */
    private function error(int $status, string $code, array $details = []): Response
    {
        return new Response($status, [], (string) json_encode([
            'error' => ['code' => $code, 'message' => 'Message of the API'] + $details,
        ]));
    }

    private function placed(string $action, string $status, string $domainStatus, int $httpStatus = 201): Response
    {
        return $this->data([
            'order' => ['id' => 7, 'action' => $action, 'status' => $status, 'created_at' => '2026-12-23T10:00:00+00:00'],
            'domain' => $this->domain(['status' => $domainStatus]),
            'balance' => '100.00',
            'warnings' => [],
        ], $httpStatus);
    }

    /**
     * @param mixed[] $changes
     *
     * @return mixed[]
     */
    private function domain(array $changes = []): array
    {
        return $changes + [
            'domain' => 'example.com',
            'status' => 'active',
            'expires_at' => '2027-12-23',
            'registered_at' => '2026-12-23',
            'nameservers' => ['ns1.example.net', 'ns2.example.net'],
            'dns' => null,
            'locked' => true,
            'privacy' => true,
        ];
    }

    /**
     * @param mixed[] $changes
     *
     * @return mixed[]
     */
    private function contact(array $changes = []): array
    {
        return ['domain' => 'example.com', 'contact' => $changes + [
            'name' => 'Test Owner',
            'email' => 'owner@example.com',
            'phone_cc' => '+20',
            'phone' => '1001234567',
            'address' => '1 Test Street',
            'city' => 'Cairo',
            'zip' => '11511',
            'country' => 'EG',
        ]];
    }

    private function requestLine(int $index): string
    {
        $request = $this->history[$index]['request'];

        return $request->getMethod() . ' ' . $request->getUri()->getPath();
    }

    /**
     * @return mixed[]
     */
    private function requestBody(int $index): array
    {
        return json_decode((string) $this->history[$index]['request']->getBody(), true);
    }
}

<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\InternetBS;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use ReflectionMethod;
use ReflectionProperty;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionProviders\DomainNames\Data\DomainInfoParams;
use Upmind\ProvisionProviders\DomainNames\Data\IpsTagParams;
use Upmind\ProvisionProviders\DomainNames\Data\RemoveGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\ResendVerificationParams;
use Upmind\ProvisionProviders\DomainNames\Data\SetGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\StatusResult;
use Upmind\ProvisionProviders\DomainNames\Data\VerificationStatusParams;
use Upmind\ProvisionProviders\DomainNames\InternetBS\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\InternetBS\Helper\InternetBSApi;
use Upmind\ProvisionProviders\DomainNames\InternetBS\Provider;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;

class ProviderTest extends TestCase
{
    use MocksInternetBSApi;

    public function test_get_status_active(): void
    {
        $provider = $this->createProvider([
            $this->registryStatusResponse('example.com', ['ok', 'clientTransferProhibited']),
            $this->domainInfoResponse('example.com', '2099/12/31'),
        ]);

        $result = $provider->getStatus($this->domainParams(DomainInfoParams::class));

        $this->assertSame(StatusResult::STATUS_ACTIVE, $result->status);
        $this->assertSame('2099-12-31 00:00:00', $result->expires_at);
        $this->assertSame(['ok', 'clientTransferProhibited'], $result->raw_statuses);
        $this->assertRequestSent(0, '/Domain/RegistryStatus', ['Domain' => 'example.com']);
        $this->assertRequestSent(1, '/Domain/Info', ['Domain' => 'example.com']);
    }

    public function test_get_status_expired_when_expiry_date_is_past(): void
    {
        $provider = $this->createProvider([
            $this->registryStatusResponse('example.com', ['ok']),
            $this->domainInfoResponse('example.com', '2020/01/01'),
        ]);

        $result = $provider->getStatus($this->domainParams(DomainInfoParams::class));

        $this->assertSame(StatusResult::STATUS_EXPIRED, $result->status);
        $this->assertSame('2020-01-01 00:00:00', $result->expires_at);
    }

    public function test_get_status_expired_during_redemption_period(): void
    {
        $provider = $this->createProvider([
            $this->registryStatusResponse('example.com', ['redemptionPeriod']),
            $this->domainInfoResponse('example.com', '2099/12/31'),
        ]);

        $result = $provider->getStatus($this->domainParams(DomainInfoParams::class));

        $this->assertSame(StatusResult::STATUS_EXPIRED, $result->status);
    }

    public function test_get_status_cancelled_when_pending_delete(): void
    {
        $provider = $this->createProvider([
            $this->registryStatusResponse('example.com', ['redemptionPeriod', 'pendingDelete']),
            $this->domainInfoResponse('example.com', '2020/01/01'),
        ]);

        $result = $provider->getStatus($this->domainParams(DomainInfoParams::class));

        $this->assertSame(StatusResult::STATUS_CANCELLED, $result->status);
    }

    public function test_get_status_unknown_for_domain_not_in_account(): void
    {
        $provider = $this->createProvider([
            $this->failureResponse('Permission denied! "example.com" permission is not granted.', 100005),
        ]);

        $result = $provider->getStatus($this->domainParams(DomainInfoParams::class));

        $this->assertSame(StatusResult::STATUS_UNKNOWN, $result->status);
        $this->assertNull($result->expires_at);
        $this->assertSame(
            ['error' => 'Provider API Error: Permission denied! "example.com" permission is not granted.'],
            $result->extra
        );
    }

    public function test_get_status_throws_for_other_errors(): void
    {
        $provider = $this->createProvider([
            $this->failureResponse('Invalid API key and/or Password', 107002),
        ]);

        $this->expectException(ProvisionFunctionError::class);
        $this->expectExceptionMessage('Invalid API key and/or Password');

        $provider->getStatus($this->domainParams(DomainInfoParams::class));
    }

    public function test_get_verification_status(): void
    {
        $provider = $this->createProvider([
            $this->verificationInfoResponse(),
        ]);

        $result = $provider->getVerificationStatus($this->domainParams(VerificationStatusParams::class));

        $this->assertSame('pending', $result->icann_verification_status);
        $this->assertSame('2026-12-31 00:00:00', $result->verification_deadline);
        $this->assertSame([
            'email' => 'domains-test@example.com',
            'initiationdate' => '2026/12/16',
            'expirationdate' => '2026/12/31',
            'repeatdate' => '2026/12/17',
            'currentstatus' => 'PENDING',
        ], $result->provider_specific_data);
        $this->assertRequestSent(0, '/Domain/RegistrantVerification/Info', ['Domain' => 'example.com']);
    }

    public function test_resend_verification_email(): void
    {
        $provider = $this->createProvider([
            $this->successResponse(['operation' => 're-sent', 'currentstatus' => 'PENDING']),
        ]);

        $result = $provider->resendVerificationEmail($this->domainParams(ResendVerificationParams::class));

        $this->assertTrue($result->success);
        $this->assertRequestSent(0, '/Domain/RegistrantVerification/Send', ['Domain' => 'example.com']);
    }

    public function test_set_glue_record_scopes_hostname_to_domain_and_returns_glue_records(): void
    {
        $provider = $this->createProvider([
            $this->hostListResponse([]),
            $this->successResponse(),
            $this->hostListResponse(['ns1.example.com' => ['1.1.1.1', '8.8.4.4']]),
        ]);

        $result = $provider->setGlueRecord(SetGlueRecordParams::create([
            'sld' => 'example',
            'tld' => 'com',
            'hostname' => 'NS1',
            'ip_1' => '1.1.1.1',
            'ip_2' => '8.8.4.4',
            'ip_3' => '1.1.1.1', // duplicate, sent once
        ]));

        $this->assertRequestSent(0, '/Domain/Host/List', ['Domain' => 'example.com', 'CompactList' => 'no']);
        $this->assertRequestSent(1, '/Domain/Host/Create', [
            'Host' => 'ns1.example.com',
            'IP_List' => '1.1.1.1,8.8.4.4',
        ]);
        $this->assertSame('Glue record ns1.example.com set', $result->getMessage());
        $this->assertSame([
            ['hostname' => 'ns1.example.com', 'ips' => ['1.1.1.1', '8.8.4.4']],
        ], $result->toArray()['glue_records']);
    }

    public function test_set_glue_record_keeps_a_full_hostname(): void
    {
        $provider = $this->createProvider([
            $this->hostListResponse(['ns1.example.com' => ['9.9.9.9']]),
            $this->successResponse(),
            $this->hostListResponse(['ns1.example.com' => ['1.1.1.1']]),
        ]);

        $provider->setGlueRecord(SetGlueRecordParams::create([
            'sld' => 'example',
            'tld' => 'com',
            'hostname' => 'ns1.example.com.',
            'ip_1' => '1.1.1.1',
        ]));

        $this->assertRequestSent(1, '/Domain/Host/Update', ['Host' => 'ns1.example.com', 'IP_List' => '1.1.1.1']);
    }

    public function test_remove_glue_record_returns_remaining_glue_records(): void
    {
        $provider = $this->createProvider([
            $this->successResponse(),
            $this->hostListResponse(['ns2.example.com' => ['1.0.0.1']]),
        ]);

        $result = $provider->removeGlueRecord(RemoveGlueRecordParams::create([
            'sld' => 'example',
            'tld' => 'com',
            'hostname' => 'ns1',
        ]));

        $this->assertRequestSent(0, '/Domain/Host/Delete', ['Host' => 'ns1.example.com']);
        $this->assertSame('Glue record ns1.example.com removed', $result->getMessage());
        $this->assertSame([
            ['hostname' => 'ns2.example.com', 'ips' => ['1.0.0.1']],
        ], $result->toArray()['glue_records']);
    }

    public function test_update_ips_tag_for_uk_domain(): void
    {
        $provider = $this->createProvider([
            $this->successResponse(['domain' => 'example.co.uk']),
        ]);

        $result = $provider->updateIpsTag(IpsTagParams::create([
            'sld' => 'example',
            'tld' => 'co.uk',
            'ips_tag' => 'NOMINET',
        ]));

        $this->assertSame('IPS tag for domain example.co.uk has been changed!', $result->getMessage());
        $this->assertRequestSent(0, '/Domain/ChangeTag/DotUK', ['Domain' => 'example.co.uk', 'NewTag' => 'NOMINET']);
    }

    public function test_update_ips_tag_rejects_non_uk_domain_without_api_request(): void
    {
        $provider = $this->createProvider([]);

        try {
            $provider->updateIpsTag(IpsTagParams::create([
                'sld' => 'example',
                'tld' => 'com',
                'ips_tag' => 'NOMINET',
            ]));

            $this->fail('Expected ProvisionFunctionError');
        } catch (ProvisionFunctionError $e) {
            $this->assertSame('IPS tag can only be changed for .uk domains', $e->getMessage());
        }

        $this->assertCount(0, $this->requestHistory);
    }

    public function test_request_log_masks_credentials_and_epp_code(): void
    {
        $logger = new class extends AbstractLogger {
            public $messages = [];

            public function log($level, $message, array $context = []): void
            {
                $this->messages[] = (string)$message;
            }
        };

        $provider = $this->createProvider([]);
        $provider->setLogger($logger);

        // Send a request through the provider's own handler stack, with a mocked response
        $getStack = new ReflectionMethod($provider, 'getGuzzleHandlerStack');
        $getStack->setAccessible(true);
        /** @var HandlerStack $stack */
        $stack = $getStack->invoke($provider);
        $stack->setHandler(new MockHandler([$this->domainInfoResponse('example.com', '2099/12/31')]));

        $configuration = new ReflectionProperty($provider, 'configuration');
        $configuration->setAccessible(true);
        $apiClass = get_class($this->getApi($provider));
        $api = new $apiClass(new Client(['handler' => $stack]), $configuration->getValue($provider));

        $api->makeRequest('/Domain/Info', [], ['Domain' => 'example.com']);

        $log = implode("\n", $logger->messages);
        $credentials = $this->expectedCredentials();

        $this->assertStringContainsString('Domain=example.com&ApiKey=[REDACTED]&Password=[REDACTED]', $log);
        $this->assertStringNotContainsString('ApiKey=' . $credentials['ApiKey'], $log);
        $this->assertStringNotContainsString($credentials['Password'], $log);
        $this->assertStringContainsString('"transferauthinfo":"[REDACTED]"', $log);
        $this->assertStringNotContainsString('example-auth-code', $log);
    }

    /**
     * @param array<int,\GuzzleHttp\Psr7\Response|\Throwable> $responses
     */
    protected function createProvider(array $responses): Provider
    {
        $configuration = new Configuration([
            'api_key' => 'testapi',
            'password' => 'testpass',
            'sandbox' => true,
        ]);

        return $this->withApi(
            new Provider($configuration),
            new InternetBSApi($this->createClient($responses), $configuration)
        );
    }

    protected function getApi(Provider $provider): InternetBSApi
    {
        $property = new ReflectionProperty(Provider::class, 'api');
        $property->setAccessible(true);

        return $property->getValue($provider);
    }

    /**
     * Use the given API client (with mocked responses) instead of the one the provider would create.
     *
     * @template T of Provider
     *
     * @param T $provider
     *
     * @return T
     */
    protected function withApi(Provider $provider, InternetBSApi $api): Provider
    {
        $provider->setLogger(new NullLogger());

        $property = new ReflectionProperty(Provider::class, 'api');
        $property->setAccessible(true);
        $property->setValue($provider, $api);

        return $provider;
    }

    /**
     * @template T
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function domainParams(string $class)
    {
        return $class::create([
            'sld' => 'example',
            'tld' => 'com',
        ]);
    }
}

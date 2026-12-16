<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\CentralNicReseller\Helper;

use CNIC\HEXONET\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Upmind\ProvisionProviders\DomainNames\CentralNicReseller\Helper\CentralNicResellerLogger;

class CentralNicResellerLoggerTest extends TestCase
{
    public function test_masks_moniker_api_key_and_password(): void
    {
        $message = $this->logPost('Domain=example.com&apikey=secret-key&password=secret-pass');

        $this->assertStringContainsString('Domain=example.com&apikey=***&password=***', $message);
        $this->assertStringNotContainsString('secret-key', $message);
        $this->assertStringNotContainsString('secret-pass', $message);
    }

    public function test_masks_parameters_case_insensitively(): void
    {
        $message = $this->logPost('ApiKey=secret-key&Password=secret-pass&Domain=example.com');

        $this->assertStringContainsString('ApiKey=***&Password=***&Domain=example.com', $message);
        $this->assertStringNotContainsString('secret-key', $message);
        $this->assertStringNotContainsString('secret-pass', $message);
    }

    public function test_masks_cnr_password_and_keeps_login(): void
    {
        $message = $this->logPost('s_login=reseller&s_pw=secret-pass&COMMAND=StatusDomain');

        $this->assertStringContainsString('s_login=reseller&s_pw=***&COMMAND=StatusDomain', $message);
        $this->assertStringNotContainsString('secret-pass', $message);
    }

    public function test_keeps_values_containing_sensitive_parameter_names(): void
    {
        $message = $this->logPost('domain=apikey-password.com&apikey=secret-key');

        $this->assertStringContainsString('domain=apikey-password.com&apikey=***', $message);
        $this->assertStringNotContainsString('secret-key', $message);
    }

    public function test_keeps_request_without_credentials_unchanged(): void
    {
        $message = $this->logPost('COMMAND=CheckDomain&domain=example.com');

        $this->assertStringContainsString('COMMAND=CheckDomain&domain=example.com', $message);
    }

    /**
     * Log the given raw POST body and return the message passed to the PSR logger.
     */
    private function logPost(string $post): string
    {
        $psrLogger = new class extends AbstractLogger {
            /** @var string[] */
            public array $messages = [];

            public function log($level, $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };

        $response = $this->createMock(Response::class);
        $response->method('getCommandPlain')->willReturn('COMMAND = Test');
        $response->method('getPlain')->willReturn('status=SUCCESS');

        (new CentralNicResellerLogger($psrLogger))->log($post, $response);

        $this->assertCount(1, $psrLogger->messages);

        return $psrLogger->messages[0];
    }
}

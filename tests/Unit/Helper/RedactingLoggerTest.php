<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\Helper;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Upmind\ProvisionProviders\DomainNames\Helper\RedactingLogger;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;

class RedactingLoggerTest extends TestCase
{
    /**
     * @dataProvider redactProvider
     */
    #[DataProvider('redactProvider')]
    public function test_redact(string $text, string $expected): void
    {
        $this->assertSame($expected, RedactingLogger::redact($text));
    }

    public static function redactProvider(): array
    {
        return [
            'form body' => [
                'Domain=example.com&ApiKey=key123&Password=p%40ss&ResponseFormat=JSON',
                'Domain=example.com&ApiKey=[REDACTED]&Password=[REDACTED]&ResponseFormat=JSON',
            ],
            'query string' => [
                'POST /Domain/Info?ApiKey=key123&Password=secret HTTP/1.1',
                'POST /Domain/Info?ApiKey=[REDACTED]&Password=[REDACTED] HTTP/1.1',
            ],
            'case-insensitive' => [
                'apikey=key123&PASSWORD=secret',
                'apikey=[REDACTED]&PASSWORD=[REDACTED]',
            ],
            'empty value' => [
                'ApiKey=&Password=',
                'ApiKey=[REDACTED]&Password=[REDACTED]',
            ],
            'LogicBoxes query' => [
                'GET /api/domains/details.json?auth-userid=123&api-key=key123&domain-name=example.com HTTP/1.1',
                'GET /api/domains/details.json?auth-userid=123&api-key=[REDACTED]&domain-name=example.com HTTP/1.1',
            ],
            'Enom query' => [
                'GET /interface.asp?UID=user&PW=token123&command=GetDomainInfo HTTP/1.1',
                'GET /interface.asp?UID=user&PW=[REDACTED]&command=GetDomainInfo HTTP/1.1',
            ],
            'similar field names kept' => [
                'Domain=example.com&DomainPassword=keep&MyApiKey=keep&NewPW=keep',
                'Domain=example.com&DomainPassword=keep&MyApiKey=keep&NewPW=keep',
            ],
            'InternetBS transfer EPP code' => [
                'Domain=example.com&transferAuthInfo=abc%26123&ApiKey=key123',
                'Domain=example.com&transferAuthInfo=[REDACTED]&ApiKey=[REDACTED]',
            ],
            'JSON EPP code in InternetBS response' => [
                '{"status":"SUCCESS","domain":"example.com","transferauthinfo":"0+F~iFb\\"lin","dnssec":"disabled"}',
                '{"status":"SUCCESS","domain":"example.com","transferauthinfo":"[REDACTED]","dnssec":"disabled"}',
            ],
            'JSON EPP code variants' => [
                '{"authCode":"a1","auth_code":"a2","AuthInfo":"a3","epp_code":"a4","domain_auth_info":"a5"}',
                '{"authCode":"[REDACTED]","auth_code":"[REDACTED]","AuthInfo":"[REDACTED]","epp_code":"[REDACTED]","domain_auth_info":"[REDACTED]"}',
            ],
            'JSON credentials, pretty printed' => [
                "{\n    \"username\": \"user\",\n    \"password\": \"secret\",\n    \"api_key\": \"key123\"\n}",
                "{\n    \"username\": \"user\",\n    \"password\": \"[REDACTED]\",\n    \"api_key\": \"[REDACTED]\"\n}",
            ],
            'JSON similar property names kept' => [
                '{"password_expires":"2027-01-01","authCodeRequired":"yes","new_password":"keep"}',
                '{"password_expires":"2027-01-01","authCodeRequired":"yes","new_password":"keep"}',
            ],
            'HTTP headers' => [
                "POST /v1/domains HTTP/1.1\r\nAuthorization: Bearer token123\r\nx-api-key: key123\r\n"
                    . "X-Signature: abc\r\nX-Username: user\r\nCookie: session=xyz\r\nHost: example.com\r\n\r\n{}",
                "POST /v1/domains HTTP/1.1\r\nAuthorization: [REDACTED]\r\nx-api-key: [REDACTED]\r\n"
                    . "X-Signature: [REDACTED]\r\nX-Username: user\r\nCookie: [REDACTED]\r\nHost: example.com\r\n\r\n{}",
            ],
            'response Set-Cookie header' => [
                "HTTP/1.1 200 OK\r\nSet-Cookie: PHPSESSID=abc; path=/\r\nContent-Type: application/json\r\n",
                "HTTP/1.1 200 OK\r\nSet-Cookie: [REDACTED]\r\nContent-Type: application/json\r\n",
            ],
            'header name only at line start' => [
                'note: the Authorization: header is missing',
                'note: the Authorization: header is missing',
            ],
            'Enom and Namecheap transfer EPP codes' => [
                'command=TP_CreateOrder&SLD1=example&AuthInfo1=abc123&EPPCode=base64:YWJj',
                'command=TP_CreateOrder&SLD1=example&AuthInfo1=[REDACTED]&EPPCode=[REDACTED]',
            ],
            'XML elements' => [
                '<interface-response><DomainName>example.com</DomainName><AuthInfo>abc123</AuthInfo>'
                    . '<EPPKey>def456</EPPKey><Password>secret</Password></interface-response>',
                '<interface-response><DomainName>example.com</DomainName><AuthInfo>[REDACTED]</AuthInfo>'
                    . '<EPPKey>[REDACTED]</EPPKey><Password>[REDACTED]</Password></interface-response>',
            ],
            'XML namespaced EPP elements' => [
                '<domain:authInfo><domain:pw>abc123</domain:pw></domain:authInfo><contact:pw roid="1">x</contact:pw>',
                '<domain:authInfo><domain:pw>[REDACTED]</domain:pw></domain:authInfo><contact:pw roid="1">[REDACTED]</contact:pw>',
            ],
            'XML CDATA value' => [
                '<authCode><![CDATA[a<b>&c]]></authCode>',
                '<authCode>[REDACTED]</authCode>',
            ],
            'OpenSRS item keys' => [
                "<item key=\"domain\">example.com</item>\n<item key=\"domain_auth_info\">abc123</item>\n"
                    . "<item key='reg_password'>secret</item>",
                "<item key=\"domain\">example.com</item>\n<item key=\"domain_auth_info\">[REDACTED]</item>\n"
                    . "<item key='reg_password'>[REDACTED]</item>",
            ],
            'XML similar element names kept' => [
                '<DomainPassword>keep</DomainPassword><pwHint>keep</pwHint><item key="password_hint">keep</item>',
                '<DomainPassword>keep</DomainPassword><pwHint>keep</pwHint><item key="password_hint">keep</item>',
            ],
            'no credentials' => [
                '{"status":"SUCCESS","domain":"example.com"}',
                '{"status":"SUCCESS","domain":"example.com"}',
            ],
        ];
    }

    public function test_log_passes_redacted_message_and_context_to_inner_logger(): void
    {
        $inner = new class extends AbstractLogger {
            public $records = [];

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message, $context];
            }
        };

        (new RedactingLogger($inner))->debug('ApiKey=key123&Password=secret', ['foo' => 'bar']);

        $this->assertSame([
            ['debug', 'ApiKey=[REDACTED]&Password=[REDACTED]', ['foo' => 'bar']],
        ], $inner->records);
    }
}

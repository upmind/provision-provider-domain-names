<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Helper;

use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;

/**
 * PSR-3 logger decorator which masks credentials in logged messages.
 */
class RedactingLogger implements LoggerInterface
{
    use LoggerTrait;

    /**
     * Form/query field names whose values must never be logged. Matched case-insensitively.
     */
    protected const REDACT_FIELDS = [
        'ApiKey', // InternetBS, Moniker, ConnectReseller, Namecheap
        'api-key', // LogicBoxes
        'Password', // InternetBS, Moniker, TPPWholesale
        'PW', // Enom
        'transferAuthInfo', // InternetBS, Moniker EPP code
    ];

    /**
     * JSON property names whose string values must never be logged. Matched case-insensitively.
     */
    protected const REDACT_JSON_FIELDS = [
        // Credentials
        'password',
        'api_key',
        'apiKey',
        'api_secret',
        'apiSecret',
        'access_token',
        'refresh_token',
        'client_secret',
        // EPP codes
        'epp_code',
        'eppCode',
        'authCode',
        'auth_code',
        'authInfo',
        'auth_info',
        'domain_auth_info',
        'transferAuthInfo',
    ];

    /**
     * HTTP header names whose values must never be logged. Matched case-insensitively.
     */
    protected const REDACT_HEADERS = [
        'Authorization',
        'Proxy-Authorization',
        'X-API-Key',
        'X-Signature',
        'Cookie',
        'Set-Cookie',
    ];

    protected LoggerInterface $logger;

    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    /**
     * @param mixed $level
     * @param string|\Stringable $message
     */
    public function log($level, $message, array $context = []): void
    {
        $this->logger->log($level, self::redact((string)$message), $context);
    }

    /**
     * Mask the values of sensitive HTTP headers, form/query fields and JSON properties.
     */
    public static function redact(string $text): string
    {
        $headers = implode('|', array_map('preg_quote', static::REDACT_HEADERS));
        $text = (string)preg_replace(
            sprintf('/^((?:%s):[ \t]*)[^\r\n]*/im', $headers),
            '$1[REDACTED]',
            $text
        );

        $fields = implode('|', array_map('preg_quote', static::REDACT_FIELDS));
        $text = (string)preg_replace(
            sprintf('/(?<=^|&|\?|\s)((?:%s)=)[^&\s]*/i', $fields),
            '$1[REDACTED]',
            $text
        );

        $jsonFields = implode('|', array_map('preg_quote', static::REDACT_JSON_FIELDS));

        return (string)preg_replace(
            sprintf('/("(?:%s)"\s*:\s*")(?:[^"\\\\]|\\\\.)*(")/i', $jsonFields),
            '$1[REDACTED]$2',
            $text
        );
    }
}

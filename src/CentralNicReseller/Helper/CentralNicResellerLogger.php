<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\CentralNicReseller\Helper;

use CNIC\CNR\Logger as BaseCNRLogger;
use Psr\Log\LoggerInterface;

/**
 * A custom PSR-3 logger for CentralNicReseller debugging.
 */
class CentralNicResellerLogger extends BaseCNRLogger
{
    /**
     * POST parameters holding credentials, masked before logging.
     *
     * CNR: s_pw (already masked by the SDK). Moniker/IBS: apikey, password (the SDK logs these unmasked).
     */
    private const SENSITIVE_PARAMS = ['s_pw', 'apikey', 'password'];

    protected LoggerInterface $logger;

    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    public function log($post, $r, $error = null): void
    {
        // Compile the Message
        $message = implode("\n", [
            '[REQUEST]',
            $r->getCommandPlain(),
            '[RAW REQUEST]',
            $this->maskSensitiveData((string) $post),
            $error ? "\n[ERROR]\n" . $error : '',
            $r->getPlain()
        ]);

        // Log the message
        $this->logger->debug("CentralNicReseller API: \n" . $message);
    }

    /**
     * Mask credential values in a URL-encoded POST body, e.g. `apikey=abc&domain=x` => `apikey=***&domain=x`.
     */
    private function maskSensitiveData(string $post): string
    {
        $params = implode('|', array_map(static fn (string $param) => preg_quote($param, '/'), self::SENSITIVE_PARAMS));

        return preg_replace('/(^|&)(' . $params . ')=[^&]*/i', '$1$2=***', $post) ?? $post;
    }
}

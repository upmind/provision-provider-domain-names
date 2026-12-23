<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\ArabyHost\Helper;

use RuntimeException;
use Throwable;

/**
 * An error answer of the ArabyHost API.
 */
class ArabyHostException extends RuntimeException
{
    /** The API sent no answer, or an answer that is not JSON. */
    public const NO_ANSWER = 'no_answer';

    /** Messages that are safe for end customers. Any other error gets a generic message. */
    private const SAFE_MESSAGES = [
        'invalid_domain' => 'Domain name is not valid',
        'tld_unsupported' => 'Domain extension is not supported',
        'invalid_years' => 'Number of years is not allowed for this domain extension',
        'invalid_dns' => 'Nameservers are not valid',
        'registrar_refused' => 'Registry refused the operation',
        'not_available' => 'Domain is not available for registration',
        'premium' => 'Premium domains are not supported',
        'taken' => 'Domain is already in the registrar account',
        'not_renewable' => 'Domain cannot be renewed in its current status',
        'not_changeable' => 'Domain cannot be changed in its current status',
        'domain_not_found' => 'Domain not found in the registrar account',
        'order_failed' => 'Operation failed several times at the registry',
    ];

    private string $errorCode;

    /** @var mixed[] */
    private array $error;

    /**
     * @param mixed[] $error The "error" object of the API answer
     */
    public function __construct(string $errorCode, array $error = [], ?Throwable $previous = null)
    {
        $this->errorCode = $errorCode;
        $this->error = $error;

        parent::__construct($this->buildMessage(), 0, $previous);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return mixed[]
     */
    public function getError(): array
    {
        return $this->error;
    }

    private function buildMessage(): string
    {
        if ($this->errorCode === 'invalid_request') {
            $fields = is_array($this->error['fields'] ?? null) ? $this->error['fields'] : [];
            $messages = array_map(static fn ($messages): string => implode(' ', (array) $messages), $fields);

            return trim('Domain data is not valid. ' . implode(' ', $messages));
        }

        return self::SAFE_MESSAGES[$this->errorCode] ?? 'Registrar cannot process the request, please try again later';
    }
}

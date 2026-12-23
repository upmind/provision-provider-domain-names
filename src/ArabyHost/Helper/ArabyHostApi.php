<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\ArabyHost\Helper;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

/**
 * ArabyHost domain reseller API client.
 *
 * @link https://arabyhost.com/en/domain-reseller/docs/
 */
class ArabyHostApi
{
    /** The API checks at most this many names in one call. */
    private const MAX_CHECK_NAMES = 50;

    /** Seconds. A registration can take up to a minute. */
    private const TIMEOUT = 90;

    private const MAX_ORDER_ATTEMPTS = 9;

    private Client $client;

    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    /**
     * @param string[] $domains
     *
     * @return array<string,mixed[]> Results by domain name
     */
    public function check(array $domains): array
    {
        $results = [];

        foreach (array_chunk($domains, self::MAX_CHECK_NAMES) as $chunk) {
            foreach ($this->request('POST', 'domains/check', ['domains' => $chunk]) as $result) {
                $results[$result['domain']] = $result;
            }
        }

        return $results;
    }

    /**
     * @return mixed[]
     */
    public function getDomain(string $domain): array
    {
        return $this->request('GET', $this->path($domain));
    }

    /**
     * @return mixed[]|null Null if the account has no contact details for this domain
     */
    public function getContact(string $domain): ?array
    {
        try {
            return $this->request('GET', $this->path($domain, 'contact'))['contact'];
        } catch (ArabyHostException $e) {
            if ($e->getErrorCode() === 'contact_unknown') {
                return null;
            }

            throw $e;
        }
    }

    /**
     * @param mixed[] $contact
     */
    public function updateContact(string $domain, array $contact): void
    {
        $this->request('PUT', $this->path($domain, 'contact'), ['contact' => $contact]);
    }

    /**
     * @param string[] $nameservers
     */
    public function updateNameservers(string $domain, array $nameservers): void
    {
        $this->request('PUT', $this->path($domain, 'nameservers'), ['nameservers' => $nameservers]);
    }

    public function lock(string $domain): void
    {
        $this->request('POST', $this->path($domain, 'lock'));
    }

    /**
     * Get the transfer code. The API also removes the transfer lock.
     */
    public function getAuthCode(string $domain): string
    {
        return (string) $this->request('GET', $this->path($domain, 'auth-code'))['auth_code'];
    }

    /**
     * @param string[] $nameservers
     * @param mixed[] $contact
     *
     * @return mixed[] The order
     */
    public function register(string $domain, int $years, array $contact, array $nameservers, bool $privacy): array
    {
        return $this->order('domains', [
            'domain' => $domain,
            'years' => $years,
            'contact' => $contact,
            'nameservers' => $nameservers,
            'privacy' => $privacy,
        ], ['register', $domain, $contact['email']]);
    }

    /**
     * @param mixed[] $contact
     *
     * @return mixed[] The order
     */
    public function transfer(string $domain, string $authCode, array $contact, bool $privacy): array
    {
        return $this->order('domains/transfer', [
            'domain' => $domain,
            'auth_code' => $authCode,
            'contact' => $contact,
            'privacy' => $privacy,
        ], ['transfer', $domain, $contact['email'], $authCode]);
    }

    /**
     * @param string $expiresAt Expiry date before the renewal
     *
     * @return mixed[] The order
     */
    public function renew(string $domain, int $years, string $expiresAt): array
    {
        return $this->order($this->path($domain, 'renew'), ['years' => $years], ['renew', $domain, $expiresAt, $years]);
    }

    /**
     * Place an order that costs money.
     *
     * The API answers a known request_id with the order it already has. An order that is sent again after a lost
     * answer is not charged twice. A failed order keeps its request_id, so the next attempt needs a new one.
     *
     * @param mixed[] $body
     * @param array<int,string|int> $identity What makes this order the same order
     *
     * @return mixed[] The order
     */
    private function order(string $path, array $body, array $identity): array
    {
        $key = substr(hash('sha256', implode('|', $identity)), 0, 40);

        for ($attempt = 1; $attempt <= self::MAX_ORDER_ATTEMPTS; $attempt++) {
            $body['request_id'] = sprintf('upmind-%s-%d', $key, $attempt);

            try {
                $placed = $this->requestTwice('POST', $path, $body);
            } catch (ArabyHostException $e) {
                if ($e->getErrorCode() === 'order_failed') {
                    continue;
                }

                throw $e;
            }

            // An old order for a domain that has left the account since then. This is a new purchase.
            if (($placed['domain']['status'] ?? null) === 'gone') {
                continue;
            }

            return $placed['order'];
        }

        throw new ArabyHostException('order_failed');
    }

    /**
     * Send a request, and send it once more if no answer arrives.
     *
     * @param mixed[] $body
     *
     * @return mixed[]
     */
    private function requestTwice(string $method, string $path, array $body): array
    {
        try {
            return $this->request($method, $path, $body);
        } catch (ArabyHostException $e) {
            if ($e->getErrorCode() !== ArabyHostException::NO_ANSWER) {
                throw $e;
            }

            return $this->request($method, $path, $body);
        }
    }

    /**
     * @param mixed[]|null $body
     *
     * @return mixed[] The "data" of the answer
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $options = [
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::TIMEOUT => self::TIMEOUT,
        ];

        if ($body !== null) {
            $options[RequestOptions::JSON] = $body;
        }

        try {
            $response = $this->client->request($method, $path, $options);
            $answer = json_decode((string) $response->getBody(), true);
        } catch (GuzzleException $e) {
            throw new ArabyHostException(ArabyHostException::NO_ANSWER, [], $e);
        }

        if (is_array($answer['data'] ?? null)) {
            return $answer['data'];
        }

        if (isset($answer['error']['code'])) {
            throw new ArabyHostException($answer['error']['code'], $answer['error']);
        }

        throw new ArabyHostException(ArabyHostException::NO_ANSWER, ['status_code' => $response->getStatusCode()]);
    }

    private function path(string $domain, ?string $action = null): string
    {
        return 'domains/' . rawurlencode($domain) . ($action === null ? '' : '/' . $action);
    }
}

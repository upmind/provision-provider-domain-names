<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\OpusDNS\Helper;

use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils as PromiseUtils;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionProviders\DomainNames\Data\ContactData;
use Upmind\ProvisionProviders\DomainNames\Data\ContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\DacDomain;
use Upmind\ProvisionProviders\DomainNames\Data\GlueRecord;
use Upmind\ProvisionProviders\DomainNames\Data\NameserversResult;
use Upmind\ProvisionProviders\DomainNames\Data\Enums\ContactType;
use Upmind\ProvisionProviders\DomainNames\Helper\Utils;
use Upmind\ProvisionProviders\DomainNames\OpusDNS\Data\Configuration;

/**
 * OpusDNS REST API client.
 */
class OpusDnsApi
{
    /**
     * @var Configuration
     */
    protected $configuration;

    /**
     * @var Client
     */
    protected $httpClient;

    public function __construct(Configuration $configuration, ?Client $httpClient = null)
    {
        $this->configuration = $configuration;
        $this->httpClient = $httpClient ?: new Client([
            'base_uri' => $configuration->getBaseUrl(),
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            'timeout' => 60,
            'connect_timeout' => 10,
        ]);
    }

    /**
     * Make an authenticated API request.
     *
     * @param string $method HTTP method (GET, POST, PATCH, PUT, DELETE)
     * @param string $path API path (without /v1 prefix)
     * @param array $options Guzzle request options
     *
     * @return array Decoded JSON response
     *
     * @throws ProvisionFunctionError
     */
    public function makeRequest(string $method, string $path, array $options = []): array
    {
        return $this->makeRequestAsync($method, $path, $options)->wait();
    }

    /**
     * Make an authenticated API request asynchronously.
     *
     * The returned promise resolves to the decoded JSON response, or rejects with a ProvisionFunctionError.
     *
     * @param string $method HTTP method (GET, POST, PATCH, PUT, DELETE)
     * @param string $path API path (without /v1 prefix)
     * @param array $options Guzzle request options
     *
     * @return PromiseInterface Resolves to the decoded JSON response (array)
     */
    public function makeRequestAsync(string $method, string $path, array $options = []): PromiseInterface
    {
        $fullPath = '/v1/' . ltrim($path, '/');

        $headers = [
            'X-API-Key' => $this->configuration->api_key,
            'Accept' => 'application/json',
        ];

        $requestOptions = array_merge_recursive($options, [
            'headers' => $headers,
        ]);

        try {
            $promise = $this->httpClient->requestAsync($method, $fullPath, $requestOptions);
        } catch (Throwable $e) {
            $promise = Create::rejectionFor($e);
        }

        return $promise
            ->then(function (ResponseInterface $response): array {
                $body = (string) $response->getBody();
                $responseData = json_decode($body, true);

                if ($responseData === null && $body !== '' && $body !== 'null') {
                    throw ProvisionFunctionError::create('Failed to decode API response')
                        ->withData(['raw_body' => Str::limit($body, 500)]);
                }

                return $responseData ?: [];
            })
            ->otherwise(function ($reason): void {
                throw $this->normalizeRequestException($reason);
            });
    }

    /**
     * Convert any request failure into a ProvisionFunctionError.
     *
     * @param mixed $reason Promise rejection reason
     */
    protected function normalizeRequestException($reason): ProvisionFunctionError
    {
        if ($reason instanceof ProvisionFunctionError) {
            return $reason;
        }

        if ($reason instanceof NetworkException) {
            return ProvisionFunctionError::create('OpusDNS API connection failed: ' . $reason->getMessage(), $reason)
                ->withData(['exception' => get_class($reason)]);
        }

        // Covers ClientException, ServerException and any other RequestException
        if ($reason instanceof RequestException) {
            return $this->handleApiException($reason);
        }

        if ($reason instanceof Throwable) {
            return ProvisionFunctionError::create('OpusDNS API error: ' . $reason->getMessage(), $reason)
                ->withData(['exception' => get_class($reason)]);
        }

        return ProvisionFunctionError::create('OpusDNS API error: request rejected')
            ->withData(['reason' => is_scalar($reason) ? $reason : gettype($reason)]);
    }

    /**
     * Convert a Guzzle exception into a ProvisionFunctionError.
     */
    protected function handleApiException(RequestException $e): ProvisionFunctionError
    {
        $response = $e instanceof ResponseException ? $e->getResponse() : null;
        $statusCode = $response ? $response->getStatusCode() : 0;
        $responseBody = $response ? json_decode((string) $response->getBody(), true) : null;

        $errorMessage = $this->parseErrorMessage($responseBody);

        return ProvisionFunctionError::create(sprintf('Provider API Error [%d]: %s', $statusCode, $errorMessage), $e)
            ->withData([
                'error' => [
                    'status_code' => $statusCode,
                    'response' => $responseBody,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                ],
            ]);
    }

    /**
     * Parse error message from API response, mapping known error types to user-friendly messages.
     */
    protected function parseErrorMessage(?array $responseBody): string
    {
        if (!is_array($responseBody)) {
            return 'Provider API Error';
        }

        $errorType = $responseBody['type'] ?? null;
        $errorCode = $responseBody['code'] ?? null;

        // Map known error types/codes to user-friendly messages
        switch ($errorType ?? $errorCode) {
            case 'domain-not-found':
            case 'ERROR_DOMAIN_NOT_FOUND':
                return 'Domain name does not exist in registrar account';
            case 'host-in-use':
            case 'ERROR_HOST_IN_USE':
                return 'Glue record is in use as a nameserver by one or more domains; update their nameservers first';
            case 'request-validation-failed':
                return $this->formatValidationError($responseBody);
            default:
                if (!empty($responseBody['detail'])) {
                    return $this->parseErrorDetail($responseBody['detail']);
                }

                // Fall back to extracting message from response
                return $responseBody['message']
                    ?? $responseBody['title']
                    ?? $responseBody['error']['message']
                    ?? $responseBody['error']
                    ?? 'Provider API Error';
        }
    }

    private function parseErrorDetail(string $detail): string
    {
        if (preg_match("/\breason=(['\"])((?:\\\\.|(?!\\1).)*)\\1/", $detail, $matches)) {
            return stripcslashes($matches[2]);
        }

        return $detail; // fall back to full error detail
    }

    /**
     * Format validation error with field details.
     */
    protected function formatValidationError(array $responseBody): string
    {
        $errors = $responseBody['errors'] ?? [];
        if (empty($errors)) {
            return $responseBody['detail'] ?? 'Request validation failed';
        }

        $messages = [];
        foreach ($errors as $error) {
            $field = $error['loc'][1] ?? 'Body';
            $msg = $error['msg'] ?? 'Invalid';
            $messages[] = sprintf('%s: %s', $field, $msg);
        }

        return 'Validation failed: ' . implode('; ', $messages);
    }

    /**
     * Redact sensitive fields from request data for logging.
     */
    protected function redactSensitive(array $data): array
    {
        if (isset($data['headers']['Authorization'])) {
            $data['headers']['Authorization'] = 'Bearer [REDACTED]';
        }

        return $data;
    }

    // =========================================================================
    // Domain Availability
    // =========================================================================

    /**
     * Check domain availability for one or more domains.
     *
     * @link https://developers.opusdns.com/api-reference#tag/domain/GET/v1/domains/check
     *
     * @param string[] $domains
     *
     * @return DacDomain[]
     */
    public function checkDomains(array $domains): array
    {
        // OpusDNS expects the `domains` query param repeated per domain (domains=a.com&domains=b.com).
        // Guzzle/http_build_query would serialize an array as domains[0]=a.com&domains[1]=b.com, so build it manually.
        $query = implode('&', array_map(static fn (string $domain): string => 'domains=' . rawurlencode($domain), $domains));

        $response = $this->makeRequest('GET', 'domains/check', [
            'query' => $query,
        ]);

        $dacDomains = [];

        foreach ($response['results'] ?? [] as $result) {
            $domain = $result['domain'] ?? '';
            $available = !empty($result['available']);
            $error = $result['error'] ?? null;

            if (!empty($error)) {
                $description = $error['detail'] ?? $error['message'] ?? $error['title'] ?? 'Domain could not be checked';
                $canRegister = false;
                $canTransfer = false;
            } elseif ($available) {
                $description = 'Domain is available to register';
                $canRegister = true;
                $canTransfer = false;
            } else {
                $description = 'Domain is not available to register'
                    . (!empty($result['reason']) ? ' (' . $result['reason'] . ')' : '');
                $canRegister = false;
                $canTransfer = true;
            }

            $dacDomains[] = DacDomain::create([
                'domain' => $domain,
                'description' => $description,
                'tld' => Utils::getTld($domain),
                'can_register' => $canRegister,
                'can_transfer' => $canTransfer,
                'is_premium' => boolval($result['is_premium'] ?? false),
            ]);
        }

        return $dacDomains;
    }

    // =========================================================================
    // Domain Info
    // =========================================================================

    /**
     * Returns raw domain data from the API.
     *
     * @link https://developers.opusdns.com/#tag/domain/GET/v1/domains/{domain_reference}
     */
    public function getRawDomainData(string $domainName): array
    {
        $response = $this->makeRequest('GET', 'domains/' . urlencode($domainName));

        return $response['data'] ?? $response;
    }

    /**
     * Get formatted domain information for a DomainResult.
     *
     * @param string $domainName The full domain name (e.g., example.com)
     * @param bool $minimal When true, skip extra API calls
     *
     * @return array Normalised domain info array
     */
    public function getDomainInfo(string $domainName, bool $minimal = false): array
    {
        $domain = $this->getRawDomainData($domainName);

        // Failed host lookups are skipped, consistent with contact lookups below
        $glueRecords = $minimal ? [] : $this->listGlueRecords($domain['hosts'] ?? [], true);

        // Parse contacts from array format (API returns [{contact_id, contact_type}, ...])
        $contacts = $minimal ? [] : $this->parseContactsFromDomain($domain);

        return [
            'id' => $domain['domain_id'] ?? $domain['id'] ?? $domain['reference'] ?? null,
            'domain' => $domain['name'] ?? $domain['domain'] ?? $domainName,
            'statuses' => $this->parseStatuses($domain),
            'locked' => $this->isDomainLocked($domain),
            'registrant' => $contacts['registrant'] ?? null,
            'billing' => $contacts['billing'] ?? null,
            'tech' => $contacts['tech'] ?? null,
            'admin' => $contacts['admin'] ?? null,
            'ns' => NameserversResult::create($this->parseNameservers($domain)),
            // API uses expires_on, created_on, updated_on (not _at suffix)
            'created_at' => Utils::formatDate($domain['created_on'] ?? $domain['created_at'] ?? null),
            'updated_at' => Utils::formatDate($domain['updated_on'] ?? $domain['updated_at'] ?? null),
            'expires_at' => Utils::formatDate($domain['expires_on'] ?? $domain['expires_at'] ?? null),
            'glue_records' => $glueRecords,
        ];
    }

    /**
     * Extract statuses from the domain API response.
     *
     * API uses registry_statuses field per DomainResponse schema.
     *
     * @return string[]
     */
    public function parseStatuses(array $domain): array
    {
        $statuses = [];

        if (isset($domain['status'])) {
            $statuses[] = strtoupper((string) $domain['status']);
        }

        // API spec uses registry_statuses
        if (isset($domain['registry_statuses']) && is_array($domain['registry_statuses'])) {
            foreach ($domain['registry_statuses'] as $status) {
                $statuses[] = strtoupper((string) $status);
            }
        }

        // Fallback for legacy format
        if (isset($domain['statuses']) && is_array($domain['statuses'])) {
            foreach ($domain['statuses'] as $status) {
                $statuses[] = strtoupper((string) $status);
            }
        }

        if (isset($domain['epp_statuses']) && is_array($domain['epp_statuses'])) {
            foreach ($domain['epp_statuses'] as $status) {
                $statuses[] = strtoupper((string) $status);
            }
        }

        return array_values(array_unique($statuses));
    }

    /**
     * Determine if the domain is locked.
     */
    protected function isDomainLocked(array $domain): bool
    {
        if (isset($domain['locked'])) {
            return (bool) $domain['locked'];
        }

        if (isset($domain['transfer_lock'])) {
            return (bool) $domain['transfer_lock'];
        }

        $statuses = $this->parseStatuses($domain);
        return in_array('CLIENTTRANSFERPROHIBITED', $statuses)
            || in_array('CLIENT_TRANSFER_PROHIBITED', $statuses);
    }

    /**
     * Parse nameservers from a domain response.
     */
    protected function parseNameservers(array $domain): array
    {
        $nameservers = $domain['nameservers'] ?? $domain['name_servers'] ?? [];
        $result = [];
        $i = 1;

        foreach ($nameservers as $ns) {
            $host = is_array($ns) ? ($ns['hostname'] ?? $ns['host'] ?? $ns['name'] ?? '') : (string) $ns;
            if ($host) {
                $result['ns' . $i] = ['host' => $host];
                $i++;
            }
        }

        return $result;
    }

    /**
     * Parse all contacts from domain response.
     *
     * API returns contacts as array: [{contact_id: "...", contact_type: "registrant"}, ...]
     *
     * @return array<string, ContactData|null> Keyed by contact type
     */
    protected function parseContactsFromDomain(array $domain): array
    {
        $contacts = $domain['contacts'] ?? [];
        $result = [
            ContactType::REGISTRANT => null,
            ContactType::ADMIN => null,
            ContactType::TECH => null,
            ContactType::BILLING => null,
        ];

        // Handle array format (API spec): [{contact_id, contact_type}, ...]
        if (isset($contacts[0]) && is_array($contacts[0])) {
            foreach ($contacts as $contactEntry) {
                $contactType = $contactEntry['contact_type'] ?? null;
                $contactId = $contactEntry['contact_id'] ?? null;

                // Use array_key_exists since isset() returns false for null values
                if ($contactType && $contactId && array_key_exists($contactType, $result)) {
                    try {
                        $result[$contactType] = $this->getContact($contactId);
                    } catch (Throwable $e) {
                        // Contact fetch failed, leave as null
                    }
                }
            }
        } else {
            // Handle legacy keyed object format: {registrant: {...}, admin: {...}}
            foreach (array_keys($result) as $type) {
                $contact = $contacts[$type] ?? null;
                if ($contact) {
                    if (is_string($contact)) {
                        try {
                            $result[$type] = $this->getContact($contact);
                        } catch (Throwable $e) {
                            // Contact fetch failed
                        }
                    } else {
                        $result[$type] = $this->parseContact($contact);
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Get contact IDs from domain response.
     *
     * API returns contacts as array: [{contact_id: "...", contact_type: "registrant"}, ...]
     *
     * @return array<string, string|null> Keyed by contact type (registrant, admin, tech, billing)
     */
    protected function getContactIdsFromDomain(array $domain): array
    {
        $contacts = $domain['contacts'] ?? [];
        $result = [
            ContactType::REGISTRANT => null,
            ContactType::ADMIN => null,
            ContactType::TECH => null,
            ContactType::BILLING => null,
        ];

        // Handle array format: [{contact_id, contact_type}, ...]
        if (isset($contacts[0]) && is_array($contacts[0])) {
            foreach ($contacts as $contactEntry) {
                $contactType = $contactEntry['contact_type'] ?? null;
                $contactId = $contactEntry['contact_id'] ?? null;

                if ($contactType && $contactId && array_key_exists($contactType, $result)) {
                    $result[$contactType] = $contactId;
                }
            }
        } else {
            // Handle keyed object format: {registrant: "contact_xxx", admin: "contact_xxx"}
            foreach (array_keys($result) as $type) {
                $contact = $contacts[$type] ?? null;
                if (is_string($contact)) {
                    $result[$type] = $contact;
                }
            }
        }

        return $result;
    }

    /**
     * Parse a contact from the domain info response.
     * @deprecated Use parseContactsFromDomain instead
     */
    protected function parseContactFromDomain(array $domain, string $type): ?ContactData
    {
        $contacts = $this->parseContactsFromDomain($domain);
        return $contacts[$type] ?? null;
    }

    /**
     * Parse a raw contact array into ContactData.
     */
    protected function parseContact(array $contact): ContactData
    {
        $name = $contact['name']
            ?? trim(($contact['first_name'] ?? $contact['firstname'] ?? '') . ' ' . ($contact['last_name'] ?? $contact['lastname'] ?? ''))
            ?: null;

        return ContactData::create([
            'organisation' => $contact['org'] ?? $contact['organization'] ?? $contact['company'] ?? null,
            'name' => $name,
            'address1' => $contact['address1'] ?? $contact['address'] ?? $contact['street'] ?? null,
            'city' => $contact['city'] ?? $contact['suburb'] ?? null,
            'state' => $contact['state'] ?? $contact['province'] ?? null,
            'postcode' => $contact['postcode'] ?? $contact['postal_code'] ?? $contact['zip'] ?? null,
            'country_code' => Utils::normalizeCountryCode(
                $contact['country_code'] ?? $contact['country'] ?? null
            ),
            'email' => $contact['email'] ?? null,
            'phone' => $contact['phone'] ?? null,
        ]);
    }

    // =========================================================================
    // Domain Registration
    // =========================================================================

    /**
     * Register a new domain.
     *
     * @param string $domainName
     * @param int $years
     * @param array $contacts Keyed by contact type constant
     * @param string[] $nameservers
     *
     * @return array API response
     */
    public function registerDomain(
        string $domainName,
        int $years,
        array $contacts,
        array $nameservers
    ): array {
        $params = [
            'name' => $domainName,
            'period' => [
                'unit' => 'y',
                'value' => $years,
            ],
            'nameservers' => array_map(fn($ns) => ['hostname' => $ns], $nameservers),
            'renewal_mode' => 'expire', // never enable auto-renew by default; Upmind handles renewals and billing
        ];

        // Map contacts - API expects ContactIdList format: {"registrant": "contact_xxx", ...}
        // Create contacts first, then reference by ID
        foreach ($contacts as $type => $contact) {
            if ($contact instanceof ContactParams) {
                $contactId = $this->createContact($contact);
                $params['contacts'][$type] = $contactId;
            }
        }

        return $this->makeRequest('POST', 'domains', [
            'json' => $params,
        ]);
    }

    /**
     * Format ContactParams into an array for the API.
     */
    protected function formatContactParams(ContactParams $contact): array
    {
        $nameParts = $this->getNameParts($contact->name ?? $contact->organisation);

        $data = [
            'first_name' => $nameParts['firstName'],
            'last_name' => $nameParts['lastName'] ?: $nameParts['firstName'],
            'email' => $contact->email ?? '',
            'phone' => Utils::internationalPhoneToEpp($contact->phone),
            'street' => $contact->address1 ?? '',
            'city' => $contact->city ?? '',
            'postal_code' => $contact->postcode ?? '',
            'country' => Utils::normalizeCountryCode($contact->country_code),
            'disclose' => false,
        ];

        // Optional fields
        if ($contact->organisation) {
            $data['org'] = $contact->organisation;
        }
        if ($contact->state) {
            $data['state'] = $contact->state;
        }

        return $data;
    }

    /**
     * Format ContactData into an array for the API.
     */
    protected function formatContactData(ContactData $contact): array
    {
        $nameParts = $this->getNameParts($contact->name ?? $contact->organisation);

        $data = [
            'first_name' => $nameParts['firstName'],
            'last_name' => $nameParts['lastName'] ?: $nameParts['firstName'],
            'email' => $contact->email ?? '',
            'phone' => Utils::internationalPhoneToEpp($contact->phone),
            'street' => $contact->address1 ?? '',
            'city' => $contact->city ?? '',
            'postal_code' => $contact->postcode ?? '',
            'country' => Utils::normalizeCountryCode($contact->country_code),
            'disclose' => false,
        ];

        if ($contact->organisation) {
            $data['org'] = $contact->organisation;
        }
        if ($contact->state) {
            $data['state'] = $contact->state;
        }

        return $data;
    }

    /**
     * Split a full name into first and last name parts.
     *
     * @param string|null $name
     *
     * @return array{firstName: string, lastName: string}
     */
    protected function getNameParts(?string $name): array
    {
        $nameParts = explode(' ', $name ?: '');
        $firstName = array_shift($nameParts) ?: '';
        $lastName = implode(' ', $nameParts);

        return compact('firstName', 'lastName');
    }

    /**
     * Create a contact and return its ID.
     *
     * @param ContactParams $contact
     * @return string Contact ID
     */
    public function createContact(ContactParams $contact): string
    {
        $response = $this->makeRequest('POST', 'contacts', [
            'json' => $this->formatContactParams($contact),
        ]);

        $data = $response['data'] ?? $response;

        return $data['id'] ?? $data['contact_id'] ?? $data['reference'] ?? '';
    }

    // =========================================================================
    // Domain Transfer
    // =========================================================================

    /**
     * Initiate a domain transfer.
     *
     * @param array<string, ContactParams|null> $contacts Keyed by contact type
     * @return array API response
     */
    public function transferDomain(
        string $domainName,
        string $eppCode,
        array $contacts
    ): array {
        $params = [
            'name' => $domainName,
            'auth_code' => $eppCode,
            'renewal_mode' => 'expire', // never enable auto-renew by default; Upmind handles renewals and billing
        ];

        // Map contacts - API expects ContactIdList format: {"registrant": "contact_xxx", ...}
        foreach ($contacts as $type => $contact) {
            if ($contact instanceof ContactParams) {
                $contactId = $this->createContact($contact);
                $params['contacts'][$type] = $contactId;
            }
        }

        return $this->makeRequest('POST', 'domains/transfer', [
            'json' => $params,
        ]);
    }

    // =========================================================================
    // Domain Renewal
    // =========================================================================

    /**
     * Renew a domain.
     *
     * @param string $domainName
     * @param int $years
     * @param string|null $currentExpiryDate ISO8601 format (required by API)
     */
    public function renewDomain(string $domainName, int $years, ?string $currentExpiryDate = null): array
    {
        $params = [
            'period' => [
                'unit' => 'y',
                'value' => $years,
            ],
        ];

        if ($currentExpiryDate !== null) {
            $params['current_expiry_date'] = $currentExpiryDate;
        }

        return $this->makeRequest('POST', 'domains/' . urlencode($domainName) . '/renew', [
            'json' => $params,
        ]);
    }

    // =========================================================================
    // Nameservers
    // =========================================================================

    /**
     * Update domain nameservers. Returns parsed nameserver data.
     *
     * @param string[] $nameservers Array of hostname strings
     */
    public function updateDomainNameservers(string $domainName, array $nameservers): array
    {
        // API expects array of Nameserver objects: [{hostname: "ns1.example.com"}, ...]
        $nameserverObjects = array_map(fn($ns) => ['hostname' => $ns], $nameservers);

        $this->makeRequest('PATCH', 'domains/' . urlencode($domainName), [
            'json' => [
                'nameservers' => $nameserverObjects,
            ],
        ]);

        // Fetch updated domain info and return nameserver data
        $response = $this->makeRequest('GET', 'domains/' . urlencode($domainName));
        $domain = $response['data'] ?? $response;

        return $this->parseNameservers($domain);
    }

    // =========================================================================
    // Domain Lock
    // =========================================================================

    /**
     * Lock or unlock a domain.
     */
    public function setDomainLock(string $domainName, bool $lock): array
    {
        $statusChangeKey = $lock ? 'add' : 'remove';

        return $this->makeRequest('PATCH', 'domains/' . urlencode($domainName), [
            'json' => [
                'status_changes' => [
                    $statusChangeKey => ['clientTransferProhibited'],
                ],
            ],
        ]);
    }

    /**
     * Get the current lock status of a domain.
     */
    public function getDomainLockStatus(string $domainName): bool
    {
        $response = $this->makeRequest('GET', 'domains/' . urlencode($domainName));
        $domain = $response['data'] ?? $response;

        return $this->isDomainLocked($domain);
    }

    // =========================================================================
    // Auto Renew
    // =========================================================================

    /**
     * Set auto-renewal for a domain.
     *
     * API uses renewal_mode enum: 'renew' (auto-renew) or 'expire' (no auto-renew)
     */
    public function setDomainAutoRenew(string $domainName, bool $autoRenew): array
    {
        return $this->makeRequest('PATCH', 'domains/' . urlencode($domainName), [
            'json' => [
                'renewal_mode' => $autoRenew ? 'renew' : 'expire',
            ],
        ]);
    }

    // =========================================================================
    // EPP Code
    // =========================================================================

    /**
     * Get the EPP/auth code for a domain.
     *
     * The auth_code is returned as part of the DomainResponse from the
     * GET /domains/{domain_name} endpoint - there is no separate auth-code endpoint.
     */
    public function getDomainEppCode(string $domainName): string
    {
        $response = $this->makeRequest('GET', 'domains/' . urlencode($domainName));
        $domain = $response['data'] ?? $response;

        return $domain['auth_code'] ?? '';
    }

    // =========================================================================
    // Contacts
    // =========================================================================

    /**
     * Get a contact by reference.
     */
    public function getContact(string $contactRef): ContactData
    {
        $response = $this->makeRequest('GET', 'contacts/' . urlencode($contactRef));
        $contact = $response['data'] ?? $response;

        return $this->parseContact($contact);
    }

    /**
     * Update a contact by reference.
     */
    public function updateContactByRef(string $contactRef, ContactParams $contact): ContactData
    {
        $response = $this->makeRequest('PATCH', 'contacts/' . urlencode($contactRef), [
            'json' => $this->formatContactParams($contact),
        ]);

        $updated = $response['data'] ?? $response;
        return $this->parseContact($updated);
    }

    /**
     * Update the registrant contact for a domain.
     *
     * Creates a new contact and associates it with the domain.
     * PATCH preserves other contacts automatically per API spec.
     */
    public function updateDomainRegistrant(string $domainName, ContactParams $registrant): ContactData
    {
        // Create a new contact and get the ID
        $newContactId = $this->createContact($registrant);

        // Update only the registrant contact - API preserves other contacts
        $this->makeRequest('PATCH', 'domains/' . urlencode($domainName), [
            'json' => [
                'contacts' => [
                    ContactType::REGISTRANT => $newContactId,
                ],
            ],
        ]);

        // Refetch to get updated contact
        $info = $this->getDomainInfo($domainName);
        return $info[ContactType::REGISTRANT];
    }

    /**
     * Update a specific contact type for a domain.
     *
     * Creates a new contact and associates it with the domain.
     * PATCH preserves other contacts automatically per API spec.
     */
    public function updateDomainContact(
        string $domainName,
        ContactParams $contact,
        string $contactType
    ): ContactData {
        $existingContacts = (new Collection($this->getRawDomainData($domainName)['contacts'] ?? []))
            ->mapWithKeys(function ($contactEntry) {
                $type = $contactEntry['contact_type'] ?? null;
                $id = $contactEntry['contact_id'] ?? null;
                return $type && $id ? [$type => $id] : [];
            })
            ->toArray();

        // Create a new contact and get the ID
        $newContactId = $this->createContact($contact);

        // Update only the specified contact type - API preserves other contacts
        $this->makeRequest('PATCH', 'domains/' . urlencode($domainName), [
            'json' => [
                'contacts' => array_merge($existingContacts, [
                    $contactType => $newContactId,
                ]),
            ],
        ]);

        // Refetch to get updated contact
        $info = $this->getDomainInfo($domainName);
        return $info[$this->mapContactTypeToCategory($contactType)] ?? $this->parseContact([]);
    }

    /**
     * Map provider contact type string to the ContactType enum value.
     *
     * OpusDNS uses the same contact type strings as ContactType enum values.
     */
    protected function mapContactTypeToCategory(string $type): string
    {
        return $type;
    }

    /**
     * Map a ContactType enum to our provider contact type string.
     *
     * OpusDNS uses the same contact type strings as ContactType enum values.
     */
    public function getProviderContactTypeValue(ContactType $contactType): string
    {
        return $contactType->getValue();
    }

    // =========================================================================
    // Glue Records
    // =========================================================================

    /**
     * List glue records for a domain.
     *
     * @param array $domainHosts The `hosts` array of the raw domain data returned by getRawDomainData()
     * @param bool $skipFailedLookups When true, hosts whose lookup fails are omitted instead of throwing
     *
     * @return GlueRecord[] In the same order as the domain's hosts
     *
     * @throws ProvisionFunctionError If any host lookup fails and $skipFailedLookups is false
     */
    public function listGlueRecords(array $domainHosts, bool $skipFailedLookups = false): array
    {
        $hostIds = array_values(array_unique(array_filter(array_map(
            static function ($host) {
                return is_array($host) ? ($host['host_id'] ?? null) : $host;
            },
            $domainHosts
        ))));

        return array_map(
            static function (array $host): GlueRecord {
                return GlueRecord::create([
                    'hostname' => $host['hostname'] ?? '',
                    'ips' => $host['ip_addresses'] ?? [],
                ]);
            },
            $this->getHostsByIds($hostIds, $skipFailedLookups)
        );
    }

    /**
     * Set (create or update) a glue record (host object).
     *
     * Creates the host; if it already exists, replaces its IP addresses instead.
     *
     * @link https://developers.opusdns.com/api-reference/tag/host/post/v1/hosts
     * @link https://developers.opusdns.com/api-reference/tag/host/put/v1/hosts/host_reference
     *
     * @param string $hostname Fully qualified hostname of the glue record, e.g. ns1.example.com
     * @param string[] $ips IPv4 and/or IPv6 addresses
     */
    public function setGlueRecord(string $hostname, array $ips): void
    {
        try {
            $this->makeRequest('POST', 'hosts', [
                'json' => [
                    'hostname' => $hostname,
                    'ip_addresses' => $ips,
                ],
            ]);
        } catch (ProvisionFunctionError $e) {
            if (($e->getData()['error']['response']['code'] ?? null) !== 'ERROR_HOST_ALREADY_EXISTS') {
                throw $e;
            }

            $this->makeRequest('PUT', 'hosts/' . urlencode($hostname), [
                'json' => [
                    'ip_addresses' => $ips,
                ],
            ]);
        }
    }

    /**
     * Remove a glue record (host object).
     *
     * Fails with ERROR_HOST_IN_USE if the host is still used as a nameserver by any domain.
     *
     * @link https://developers.opusdns.com/api-reference/tag/host/delete/v1/hosts/host_reference
     *
     * @param string $hostname Fully qualified hostname of the glue record, e.g. ns1.example.com
     */
    public function removeGlueRecord(string $hostname): void
    {
        $this->makeRequest('DELETE', 'hosts/' . urlencode($hostname));
    }

    // =========================================================================
    // Verification
    // =========================================================================

    /**
     * Get domain verification status.
     *
     * OpusDNS uses contact-level verification rather than domain-level ICANN verification.
     * This method checks the registrant contact's verification status.
     */
    public function getDomainVerificationInfo(string $domainName): array
    {
        $response = $this->makeRequest('GET', 'domains/' . urlencode($domainName));
        $domain = $response['data'] ?? $response;

        // Get the registrant contact ID to check its verification status
        $contactIds = $this->getContactIdsFromDomain($domain);
        $registrantContactId = $contactIds[ContactType::REGISTRANT] ?? null;

        $icannStatus = 'unknown';
        $verificationDeadline = null;

        if ($registrantContactId) {
            try {
                $verificationResponse = $this->makeRequest(
                    'GET',
                    'contacts/' . urlencode($registrantContactId) . '/verification'
                );
                $verification = $verificationResponse['data'] ?? $verificationResponse;

                // Map OpusDNS status to ICANN verification status
                $icannStatus = !empty($verification['status']) ? strtolower($verification['status']) : 'unknown';
                $verificationDeadline = $verification['expires_on'] ?? $verification['deadline'] ?? $verification['canceled_on'] ?? null;
            } catch (Throwable $e) {
                // Contact verification not found or not required - this is normal
                // Many contacts may not have active verification requests
                $icannStatus = 'verified';
            }
        }

        return [
            'icann_verification_status' => $icannStatus,
            'cctld_verification_status' => null,
            'verification_deadline' => $verificationDeadline,
            'provider_specific_data' => $verification ?? null,
        ];
    }

    /**
     * Resend verification email for a domain's registrant contact.
     *
     * OpusDNS uses contact-level verification rather than domain-level.
     * This method gets the registrant contact ID and starts a new email verification.
     */
    public function resendVerificationEmail(string $domainName): array
    {
        // Get raw domain response (not the transformed getDomainInfo result)
        $response = $this->makeRequest('GET', 'domains/' . urlencode($domainName));
        $domain = $response['data'] ?? $response;

        // Extract registrant contact ID from the raw contacts array
        $contactIds = $this->getContactIdsFromDomain($domain);
        $registrantContactId = $contactIds[ContactType::REGISTRANT] ?? null;

        if (!$registrantContactId) {
            throw new ProvisionFunctionError('Unable to find registrant contact for domain');
        }

        // Start a new email verification for the registrant contact
        return $this->makeRequest(
            'POST',
            'contacts/' . urlencode($registrantContactId) . '/verification',
            ['query' => ['type' => 'email']]
        );
    }

    // =========================================================================
    // Events (Polling)
    // =========================================================================

    /**
     * Fetch unacknowledged events from the API.
     *
     * @param int $limit Maximum number of events to return
     * @param Carbon|null $since Only return events created after this date
     *
     * @return array{count_remaining: int, events: array}
     */
    public function getEvents(int $limit = 100, ?Carbon $since = null): array
    {
        $queryParams = [
            'page_size' => min($limit, 1000),
            'acknowledged' => 'false',
            'sort_by' => 'created_on',
            'sort_order' => 'asc',
        ];

        $response = $this->makeRequest('GET', 'events', [
            'query' => $queryParams,
        ]);

        $events = $response['data'] ?? $response['items'] ?? [];
        $totalCount = $response['total'] ?? $response['total_count'] ?? count($events);
        $pageSize = $response['page_size'] ?? $limit;

        // Filter by date if provided
        if ($since !== null) {
            $events = array_filter($events, function ($event) use ($since) {
                $createdOn = $event['created_on'] ?? null;
                if (!$createdOn) {
                    return true;
                }
                return Carbon::parse($createdOn)->gte($since);
            });
        }

        return [
            'count_remaining' => max(0, $totalCount - count($events)),
            'events' => array_values($events),
        ];
    }

    /**
     * Acknowledge an event by ID.
     */
    public function acknowledgeEvent(string $eventId): void
    {
        $this->makeRequest('POST', 'events/' . urlencode($eventId) . '/acknowledge');
    }

    /**
     * OpusDNS has no list endpoint for host objects; the domain response only carries the IDs of its
     * subordinate hosts (`hosts[].host_id`), so each host is fetched individually, in parallel.
     *
     * @link https://developers.opusdns.com/api-reference/tag/host/get/v1/hosts/host_reference
     *
     * @param string[] $hostsIds Host IDs (e.g. `host_01h455vb4pex5vsknk084sn02q`)
     * @param bool $skipFailed When true, failed lookups are omitted instead of throwing
     *
     * @return array<int, array{host_id?: string, hostname?: string, ip_addresses?: string[]}> List of decoded
     *  HostResponse bodies, in the same order as `$hostsIds`. When `$skipFailed` is true, failed lookups are
     *  omitted and the list is re-indexed, so it may be shorter than `$hostsIds`.
     *
     * @throws ProvisionFunctionError If any lookup fails and `$skipFailed` is false
     */
    private function getHostsByIds(array $hostsIds, bool $skipFailed = false): array
    {
        $promises = array_map(
            fn (string $hostId): PromiseInterface => $this->makeRequestAsync('GET', 'hosts/' . urlencode($hostId)),
            $hostsIds
        );

        if (!$skipFailed) {
            return PromiseUtils::all($promises)->wait();
        }

        $hosts = [];

        foreach (PromiseUtils::settle($promises)->wait() as $result) {
            if ($result['state'] === PromiseInterface::FULFILLED) {
                $hosts[] = $result['value'];
            }
        }

        return $hosts;
    }
}

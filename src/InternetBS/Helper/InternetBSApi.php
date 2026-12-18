<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\InternetBS\Helper;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils as PromiseUtils;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionProviders\DomainNames\Data\ContactData;
use Upmind\ProvisionProviders\DomainNames\Data\ContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\DacDomain;
use Upmind\ProvisionProviders\DomainNames\Data\Enums\ContactType;
use Upmind\ProvisionProviders\DomainNames\Data\GlueRecord;
use Upmind\ProvisionProviders\DomainNames\Data\NameserversResult;
use Upmind\ProvisionProviders\DomainNames\Helper\Utils;
use Upmind\ProvisionProviders\DomainNames\InternetBS\Data\Configuration;

/**
 * InternetBS Domains API client.
 */
class InternetBSApi
{
    /**
     * Contact Types
     */
    public const CONTACT_TYPE_REGISTRANT = 'Registrant';
    public const CONTACT_TYPE_TECH = 'Technical';
    public const CONTACT_TYPE_ADMIN = 'Admin';
    public const CONTACT_TYPE_BILLING = 'Billing';

    protected Client $client;

    protected Configuration $configuration;

    public function __construct(Client $client, Configuration $configuration)
    {
        $this->client = $client;
        $this->configuration = $configuration;
    }

    public function getApiBaseUrl(): string
    {
        return $this->configuration->isSandbox()
            ? 'https://testapi.internet.bs'
            : 'https://api.internet.bs';
    }

    /**
     * POST (recommended by the API) sends $body and the credentials as a form body.
     * GET sends $query and the credentials in the URL.
     * The API does not read JSON request bodies.
     *
     * @param array|null $query URL query parameters (GET: also the command parameters)
     * @param array|null $body Command parameters, sent as the POST form body
     * @param string $method HTTP method; POST (recommended) or GET
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     * @throws \InvalidArgumentException
     */
    public function asyncRequest(
        string $command,
        ?array $query = null,
        ?array $body = null,
        string $method = 'POST'
    ): Promise {
        // Do not allow HTTP methods other than POST and GET
        if ($method !== 'POST' && $method !== 'GET') {
            throw new InvalidArgumentException('Invalid HTTP method: ' . $method);
        }

        $url = sprintf('%s/%s', $this->getApiBaseUrl(), ltrim($command, '/'));

        $requestCredentials = [
            'ApiKey' => $this->configuration->getApiKey(),
            'Password' => $this->configuration->getPassword(),
        ];

        $requestResponseFormat = [
            'ResponseFormat' => 'JSON'
        ];

        if ($method === 'GET') {
            $queryParams = array_merge($query ?? [], $requestCredentials, $requestResponseFormat);

            $requestParams = [
                'query' => $queryParams
            ];
        } else {
            $formParams = array_merge($body ?? [], $requestCredentials, $requestResponseFormat);

            $requestParams = [
                'query' => $query ?? [],
                'form_params' => $formParams
            ];
        }

        foreach ($requestParams as $key => $requestParam) {
            if (empty($requestParam)) {
                unset($requestParams[$key]);
            }
        }

        /** @var \GuzzleHttp\Promise\Promise $promise */
        $promise = $this->client->requestAsync($method, $url, $requestParams)
            ->then(function (Response $response) {
                $result = $response->getBody()->getContents();

                $response->getBody()->close();

                if ($result === '') {
                    return null;
                }

                return $this->parseResponseData($result);
            });

        return $promise;
    }

    /**
     * @see asyncRequest()
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     * @throws \InvalidArgumentException
     */
    public function makeRequest(
        string $command,
        ?array $query = null,
        ?array $body = null,
        string $method = 'POST'
    ): ?array {
        return $this->asyncRequest($command, $query, $body, $method)->wait();
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    private function parseResponseData(string $result): array
    {
        $parsedResult = json_decode($result, true);

        if (!$parsedResult) {
            throw ProvisionFunctionError::create('Unknown Provider API Error')
                ->withData([
                    'response' => $result,
                ]);
        }

        if ($error = $this->getResponseErrorMessage($parsedResult)) {
            throw ProvisionFunctionError::create($error)
                ->withData([
                    'response' => $parsedResult,
                ]);
        }

        return $parsedResult;
    }

    protected function getResponseErrorMessage($responseData): ?string
    {
        if (strtolower($responseData['status'] ?? '') === 'failure') {
            if (isset($responseData['message'])) {
                $errorMessage = $responseData['message'];
            } elseif (isset($responseData['product']) && isset($responseData['product'][0]['message'])) {
                $errorMessage = $responseData['product'][0]['message'];
            }

            $errorMessage = sprintf('Provider API Error: %s', $errorMessage ?? 'Unknown Error');
        }

        return $errorMessage ?? null;
    }

    /**
     * Check the domains concurrently, since the API checks one domain per request.
     *
     * A domain whose check fails (e.g. unsupported extension) is returned as not available with the error
     * as its description, so it doesn't fail the other domains. If every check fails (e.g. invalid
     * credentials), the first error is thrown.
     *
     * @param string[] $domains
     *
     * @return DacDomain[]
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function checkMultipleDomains(array $domains)
    {
        $promises = array_map(function ($domain) {
            return $this->asyncRequest('/Domain/Check', [], ['Domain' => $domain])
                ->then(function (array $result) {
                    $canRegister = $result['status'] === 'AVAILABLE';
                    $canTransfer = $result['status'] === 'UNAVAILABLE';
                    $description = sprintf(
                        'Domain is %s to register',
                        $canRegister ? 'available' : 'not available'
                    );

                    return DacDomain::create([
                        'domain' => $result['domain'],
                        'description' => $description,
                        'tld' => Utils::getTld($result['domain']),
                        'can_register' => $canRegister,
                        'can_transfer' => $canTransfer,
                        'is_premium' => false,
                    ]);
                });
        }, $domains);

        $results = PromiseUtils::settle($promises)->wait();

        $rejected = array_filter($results, function (array $result) {
            return $result['state'] === PromiseInterface::REJECTED;
        });

        if (count($rejected) === count($results) && $first = reset($rejected)) {
            throw $first['reason'];
        }

        return array_map(function (array $result, string $domain) {
            if ($result['state'] === PromiseInterface::FULFILLED) {
                return $result['value'];
            }

            $error = $result['reason'];

            return DacDomain::create([
                'domain' => $domain,
                'description' => $error instanceof ProvisionFunctionError
                    ? $error->getMessage()
                    : 'Domain availability check failed',
                'tld' => Utils::getTld($domain),
                'can_register' => false,
                'can_transfer' => false,
                'is_premium' => false,
            ]);
        }, $results, array_values($domains));
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getDomainInfo(string $domainName): array
    {
        $response = $this->makeRequest('/Domain/Info', [], ['Domain' => $domainName]);

        return [
            'id' => 'N/A',
            'domain' => (string)$response['domain'],
            'statuses' => [$response['domainstatus']],
            'locked' => $response['registrarlock'] == 'ENABLED',
            'registrant' => isset($response['contacts']['registrant'])
                ? $this->parseContact($response['contacts']['registrant'])
                : null,
            'billing' => isset($response['contacts']['billing'])
                ? $this->parseContact($response['contacts']['billing'])
                : null,
            'tech' => isset($response['contacts']['technical'])
                ? $this->parseContact($response['contacts']['technical'])
                : null,
            'admin' => isset($response['contacts']['admin'])
                ? $this->parseContact($response['contacts']['admin'])
                : null,
            'ns' => NameserversResult::create($this->parseNameservers($response['nameserver'] ?? [])),
            'created_at' => $response['registrationdate'] != 'n/a'
                ? Utils::formatDate((string)$response['registrationdate'])
                : null,
            'updated_at' => null,
            'expires_at' => isset($response['expirationdate']) && $response['expirationdate'] != 'n/a'
                ? Utils::formatDate($response['expirationdate'])
                : null,
        ];
    }

    private function parseContact(array $contact): ContactData
    {
        return ContactData::create([
            'organisation' => (string)$contact['organization'] ?: null,
            'name' => $contact['firstname'] . ' ' . $contact['lastname'],
            'address1' => (string)$contact['street'],
            'city' => (string)$contact['city'],
            'state' => (string)$contact['state'] ?: null,
            'postcode' => (string)$contact['postalcode'],
            'country_code' => Utils::normalizeCountryCode((string)$contact['countrycode']),
            'email' => (string)$contact['email'],
            'phone' => (string)$contact['phonenumber'],
        ]);
    }

    private function parseNameservers(array $nameservers): array
    {
        $result = [];

        if (count($nameservers) > 0) {
            foreach ($nameservers as $i => $ns) {
                $result['ns' . ($i + 1)] = ['host' => (string)$ns];
            }
        }

        return $result;
    }

    /**
     * @param ContactParams[] $contacts
     * @param string[] $nameServers
     *
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function register(string $domainName, int $years, array $contacts, array $nameServers): void
    {
        $params = [
            'Domain' => $domainName,
            'Ns_list' => implode(', ', $nameServers),
            'Period' => $years . 'Y',
        ];

        foreach ($contacts as $type => $contact) {
            $contactParams = $this->setContactParams($contact, $type);
            $params = array_merge($params, $contactParams);
        }

        $this->makeRequest('/Domain/Create', [], $params);
    }

    /**
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    private function setContactParams(ContactParams $contactParams, string $type): array
    {
        $nameParts = $this->getNameParts($contactParams->name ?? $contactParams->organisation);

        return [
            "{$type}_Street" => $contactParams->address1,
            "{$type}_City" => $contactParams->city,
            "{$type}_CountryCode" => Utils::normalizeCountryCode($contactParams->country_code),
            "{$type}_PostalCode" => $contactParams->postcode,
            "{$type}_State" => $contactParams->state ?: '',
            "{$type}_Organization" => $contactParams->organisation ?: '',
            "{$type}_FirstName" => $nameParts['firstName'],
            "{$type}_LastName" => $nameParts['lastName'] ?: $nameParts['firstName'],
            "{$type}_Email" => $contactParams->email,
            "{$type}_PhoneNumber" => Utils::internationalPhoneToEpp($contactParams->phone),
        ];
    }

    private function getNameParts(?string $name): array
    {
        $nameParts = explode(" ", $name);
        $firstName = array_shift($nameParts);
        $lastName = implode(" ", $nameParts);

        return compact('firstName', 'lastName');
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getDomainEppCode(string $domainName): ?string
    {
        $response = $this->makeRequest('/Domain/Info', [], ['Domain' => $domainName]);

        return $response['transferauthinfo'] ?? null;
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function setRenewalMode(string $domainName, bool $autoRenew)
    {
        $params = [
            'Domain' => $domainName,
            'AutoRenew' => $autoRenew ? 'YES' : 'NO',
        ];

        $this->makeRequest('/Domain/Update', [], $params);
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getRegistrarLockStatus(string $domainName): bool
    {
        $response = $this->makeRequest('/Domain/RegistrarLock/Status', [], ['Domain' => $domainName]);

        return strtolower($response['registrar_lock_status'] ?? '') === 'locked';
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function setRegistrarLock(string $domainName, bool $lock): void
    {
        $params = [
            'Domain' => $domainName,
            'registrarLock' => $lock ? 'ENABLED' : 'DISABLED',
        ];

        $this->makeRequest('/Domain/Update', [], $params);
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function updateNameservers(string $domainName, array $nameServers): NameserversResult
    {
        $params = [
            'Domain' => $domainName,
            'Ns_list' => implode(', ', $nameServers),
        ];

        $this->makeRequest('/Domain/Update', [], $params);

        return $this->getDomainInfo($domainName)['ns'];
    }

    /**
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function updateRegistrantContact(string $domainName, ContactParams $contactParams): ContactData
    {
        $params = [
            'Domain' => $domainName,
        ];

        $registrantParams = $this->setContactParams($contactParams, self::CONTACT_TYPE_REGISTRANT);

        $params = array_merge($params, $registrantParams);

        $this->makeRequest('/Domain/Update', [], $params);

        return $this->getDomainInfo($domainName)['registrant'];
    }

    /**
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function updateContact(
        string $domainName,
        ContactParams $contactParams,
        ContactType $contactType
    ): ContactData {
        if ($contactType->equals(ContactType::REGISTRANT())) {
            return $this->updateRegistrantContact($domainName, $contactParams);
        }

        $params = [
            'Domain' => $domainName,
        ];

        $contact = $this->setContactParams($contactParams, $this->getProviderContactTypeValue($contactType));

        $params = array_merge($params, $contact);

        $this->makeRequest('/Domain/Update', [], $params);

        return $this->getDomainInfo($domainName)[$contactType->getValue()];
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function renew(string $domainName, int $period): void
    {
        $params = [
            'Domain' => $domainName,
            'Period' => $period . 'Y',
        ];

        $this->makeRequest('/Domain/Renew', [], $params);
    }

    /**
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function initiateTransfer(string $domainName, string $eppCode, array $contacts): string
    {
        $params = [
            'Domain' => $domainName,
            'transferAuthInfo' => $eppCode,
        ];

        foreach ($contacts as $type => $contact) {
            $contactParams = $this->setContactParams($contact, $type);
            $params = array_merge($params, $contactParams);
        }

        $response = $this->makeRequest('/Domain/Transfer/Initiate', [], $params);

        return (string)$response['transactid'];
    }

    /**
     * Latest entry of the domain's transfer history, e.g. `['date' => '2026/12/17', 'statusmessage' => 'Pending refund', ...]`.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getLatestTransferHistory(string $domainName): ?array
    {
        $response = $this->makeRequest('/Domain/Transfer/History', [], ['Domain' => $domainName]);
        $history = array_values((array)($response['history'] ?? []));

        return $history ? end($history) : null;
    }

    /**
     * @return string[] Registry (EPP) statuses, e.g. ok, clientTransferProhibited
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getRegistryStatuses(string $domainName): array
    {
        $response = $this->makeRequest('/Domain/RegistryStatus', [], ['Domain' => $domainName]);

        return array_values((array)($response['registrystatus'] ?? []));
    }

    /**
     * Get the registrant email verification details: email, initiationdate, expirationdate, currentstatus.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getRegistrantVerification(string $domainName): array
    {
        return $this->makeRequest('/Domain/RegistrantVerification/Info', [], ['Domain' => $domainName]);
    }

    /**
     * Start, or restart, the registrant email verification.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function sendRegistrantVerification(string $domainName): void
    {
        $this->makeRequest('/Domain/RegistrantVerification/Send', [], ['Domain' => $domainName]);
    }

    /**
     * @return GlueRecord[] Hosts (glue records) defined under the domain
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function listGlueRecords(string $domainName): array
    {
        $response = $this->makeRequest('/Domain/Host/List', [], [
            'Domain' => $domainName,
            'CompactList' => 'no',
        ]);

        $glueRecords = [];

        // hosts and their IPs are keyed from 1
        foreach ((array)($response['host'] ?? []) as $host) {
            if (empty($host['hostname'])) {
                continue;
            }

            $glueRecords[] = GlueRecord::create()
                ->setHostname($host['hostname'])
                ->setIps(array_values(array_filter((array)($host['ip'] ?? []))));
        }

        return $glueRecords;
    }

    /**
     * Create the host, or replace its IPs if it already exists.
     *
     * @param string[] $ips
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function setGlueRecord(string $domainName, string $hostname, array $ips): void
    {
        $exists = false;

        foreach ($this->listGlueRecords($domainName) as $glueRecord) {
            if (strtolower($glueRecord->hostname) === $hostname) {
                $exists = true;
                break;
            }
        }

        $this->makeRequest($exists ? '/Domain/Host/Update' : '/Domain/Host/Create', [], [
            'Host' => $hostname,
            'IP_List' => implode(',', $ips),
        ]);
    }

    /**
     * Fails if the host is in use as a name server by any domain.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function removeGlueRecord(string $hostname): void
    {
        $this->makeRequest('/Domain/Host/Delete', [], ['Host' => $hostname]);
    }

    /**
     * Change the IPS tag of a .uk domain, transferring it away to the registrar with that tag.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function changeTagDotUk(string $domainName, string $newTag): void
    {
        $this->makeRequest('/Domain/ChangeTag/DotUK', [], [
            'Domain' => $domainName,
            'NewTag' => $newTag,
        ]);
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    private function getProviderContactTypeValue(ContactType $contactType): string
    {
        switch ($contactType) {
            case $contactType->equals(ContactType::REGISTRANT()):
                return self::CONTACT_TYPE_REGISTRANT;
            case $contactType->equals(ContactType::ADMIN()):
                return self::CONTACT_TYPE_ADMIN;
            case $contactType->equals(ContactType::TECH()):
                return self::CONTACT_TYPE_TECH;
            case $contactType->equals(ContactType::BILLING()):
                return self::CONTACT_TYPE_BILLING;
            default:
                throw ProvisionFunctionError::create(
                    'Contact type not supported by InternetBS: ' . $contactType->getValue()
                );
        }
    }
}

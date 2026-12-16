<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Moniker\Helper;

use CNIC\HEXONET\Response as HexonetResponse;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionProviders\DomainNames\CentralNicReseller\Helper\CentralNicResellerApi;
use Upmind\ProvisionProviders\DomainNames\Data\ContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\RegisterContactParams;
use Upmind\ProvisionProviders\DomainNames\Helper\Utils;

/**
 * Moniker API client.
 *
 * Uses the same CentralNic SDK as CentralNic Reseller (registrar `MONIKER`), but Moniker's API differs:
 * each command is a URL path (e.g. `Domain/Info`) instead of a `COMMAND` parameter, parameter names differ,
 * and responses are flat key=value hashes (e.g. `nameserver_0`) instead of `PROPERTY` arrays.
 *
 * @link https://www.moniker.com/api-docs/
 */
class MonikerApi extends CentralNicResellerApi
{
    public const CONTACT_TYPE_REGISTRANT = 'Registrant';
    public const CONTACT_TYPE_ADMIN = 'Admin';
    public const CONTACT_TYPE_TECH = 'Technical';
    public const CONTACT_TYPE_BILLING = 'Billing';

    /**
     * @var \CNIC\MONIKER\SessionClient
     */
    protected $client;

    /**
     * Flag indicating Moniker API does not use session-based authentication, overrides default CNR behavior.
     */
    protected bool $sessionBasedApi = false;

    /**
     * @param int $period Not used; Moniker does not support renewing on transfer. Renew once the transfer completes.
     *
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function initiateTransfer(
        string $domain,
        int $period,
        ?string $eppCode,
        ?RegisterContactParams $ownerContact = null,
        ?RegisterContactParams $adminContact = null,
        ?RegisterContactParams $techContact = null,
        ?RegisterContactParams $billingContact = null
    ): array {
        $params = [
            'Domain' => $domain,
            'transferAuthInfo' => (string) $eppCode,
        ];

        if (Utils::tldSupportsTransferContacts(Utils::getTld($domain))) {
            $params = array_merge($params, $this->getContactsParams([
                self::CONTACT_TYPE_REGISTRANT => $ownerContact,
                self::CONTACT_TYPE_ADMIN => $adminContact,
                self::CONTACT_TYPE_TECH => $techContact,
                self::CONTACT_TYPE_BILLING => $billingContact,
            ]));
        }

        return $this->runCommand('Domain/Transfer/Initiate', $params)->getHash();
    }

    /**
     * Moniker has no contact objects; contact details are set per domain.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function createContact(ContactParams $contact): string
    {
        throw ProvisionFunctionError::create('Operation not supported');
    }

    /**
     * @param string[] $nameServers Name server hosts (keys are ignored)
     *
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function register(
        string $domain,
        int $period,
        array $nameServers,
        RegisterContactParams $ownerContact,
        RegisterContactParams $adminContact,
        RegisterContactParams $techContact,
        RegisterContactParams $billingContact
    ): array {
        $params = [
            'Domain' => $domain,
            'Period' => $period . 'Y',
        ];

        if (!empty($nameServers)) {
            $params['Ns_list'] = implode(',', array_values($nameServers));
        }

        $params = array_merge($params, $this->getContactsParams([
            self::CONTACT_TYPE_REGISTRANT => $ownerContact,
            self::CONTACT_TYPE_ADMIN => $adminContact,
            self::CONTACT_TYPE_TECH => $techContact,
            self::CONTACT_TYPE_BILLING => $billingContact,
        ]));

        return $this->runCommand('Domain/Create', $params)->getHash();
    }

    /**
     * @param string[] $nameservers
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function updateNameservers(string $domain, array $nameservers): array
    {
        return $this->runCommand('Domain/Update', [
            'Domain' => $domain,
            'Ns_list' => implode(',', array_values($nameservers)),
        ])->getHash();
    }

    /**
     * Get domain status, mapped to the CNR StatusDomain response structure used by the provider:
     * `PROPERTY.STATUS` (registry statuses) and `PROPERTY.PAIDUNTILDATE`.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function statusDomain(string $domain): array
    {
        $info = $this->runCommand('Domain/Info', ['Domain' => $domain])->getHash();
        $registryStatus = $this->runCommand('Domain/RegistryStatus', ['Domain' => $domain])->getHash();

        $statuses = [];
        for ($i = 0; ; $i++) {
            $index = 'registrystatus_' . $i;

            if (!isset($registryStatus[$index])) {
                break;
            }

            $statuses[] = $registryStatus[$index];
        }

        $paidUntil = $info['paiduntil'] ?? $info['expirationdate'] ?? null;

        return [
            'PROPERTY' => [
                'STATUS' => $statuses,
                'PAIDUNTILDATE' => $paidUntil && strtolower($paidUntil) !== 'n/a' ? [$paidUntil] : [],
            ],
        ];
    }

    /**
     * Moniker has no equivalent of CNR's StatusDomainHistory.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function statusDomainHistory(string $domain): array
    {
        throw ProvisionFunctionError::create('Operation not supported');
    }

    /**
     * Check domain availability; `status` is AVAILABLE, UNAVAILABLE or FAILURE.
     *
     * @return array<string,string> Moniker response hash
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function checkDomain(string $domain): array
    {
        return $this->runCommand('Domain/Check', ['Domain' => $domain])->getHash();
    }

    protected function getSandboxApiUrl(): string
    {
        return 'https://testapi.moniker.com/';
    }

    /**
     * Run a command against the API.
     *
     * Moniker commands are API paths, e.g. `Domain/Info`. Only `FAILURE` responses are errors, since
     * some commands report other statuses on success (e.g. `Domain/Check` returns AVAILABLE/UNAVAILABLE).
     *
     * @param string $command API command path, e.g. `Domain/Info`
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    protected function runCommand(string $command, array $parameters = []): HexonetResponse
    {
        $response = $this->client->request($parameters, $command);

        if ($response->isError()) {
            throw ProvisionFunctionError::create(sprintf('Provider API Error: %s', $response->getDescription()))
                ->withData([
                    'response' => $response->getHash(),
                ]);
        }

        return $response;
    }

    /**
     * @param array<string,RegisterContactParams|null> $contacts Keyed by Moniker contact type
     *
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    private function getContactsParams(array $contacts): array
    {
        $params = [];

        foreach ($contacts as $type => $contact) {
            if ($contact === null) {
                continue;
            }

            if (!$contact->register) {
                throw ProvisionFunctionError::create(
                    sprintf('%s contact details are required; Moniker does not support contact IDs', $type)
                );
            }

            $params[] = $this->transformMonikerContactParams($contact->register, $type);
        }

        return array_merge([], ...$params);
    }

    /**
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     */
    private function transformMonikerContactParams(ContactParams $contact, string $type): array
    {
        $name = $contact->name ?: $contact->organisation;
        @[$firstName, $lastName] = explode(' ', (string)$name, 2);

        return [
            "{$type}_FirstName" => $firstName,
            "{$type}_LastName" => !empty($lastName) ? $lastName : $firstName,
            "{$type}_Organization" => $contact->organisation ?? '',
            "{$type}_Email" => $contact->email,
            "{$type}_PhoneNumber" => Utils::internationalPhoneToEpp($contact->phone),
            "{$type}_Street" => $contact->address1,
            "{$type}_City" => $contact->city,
            "{$type}_State" => $contact->state ?? '',
            "{$type}_PostalCode" => $contact->postcode,
            "{$type}_CountryCode" => Utils::normalizeCountryCode($contact->country_code),
        ];
    }
}

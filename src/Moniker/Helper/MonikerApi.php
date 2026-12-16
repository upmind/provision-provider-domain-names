<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Moniker\Helper;

use CNIC\HEXONET\Response as HexonetResponse;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionProviders\DomainNames\CentralNicReseller\Helper\CentralNicResellerApi;
use Upmind\ProvisionProviders\DomainNames\Data\ContactData;
use Upmind\ProvisionProviders\DomainNames\Data\ContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\DacDomain;
use Upmind\ProvisionProviders\DomainNames\Data\Enums\ContactType;
use Upmind\ProvisionProviders\DomainNames\Data\GlueRecord;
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
     * Moniker has no equivalent of CNR's StatusDomainHistory, so return an empty history;
     * the provider then reports the status of a domain which is not in the account as unknown.
     */
    public function statusDomainHistory(string $domain): array
    {
        return ['PROPERTY' => []];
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

    /**
     * @param string[] $domains
     *
     * @return DacDomain[]
     */
    public function checkMultipleDomains(array $domains): array
    {
        return array_map(function (string $domain): DacDomain {
            try {
                $status = $this->checkDomain($domain)['status'] ?? null;
                $description = sprintf(
                    'Domain is %s to register',
                    $status === 'AVAILABLE' ? 'available' : 'not available'
                );
            } catch (ProvisionFunctionError $e) {
                $status = null;
                $description = $e->getMessage();
            }

            return DacDomain::create([
                'domain' => $domain,
                'description' => $description,
                'tld' => Utils::getTld($domain),
                'can_register' => $status === 'AVAILABLE',
                'can_transfer' => $status === 'UNAVAILABLE',
                'is_premium' => false,
            ]);
        }, $domains);
    }

    /**
     * Get domain info, in the same structure as the CNR EPP helper.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getDomainInfo(string $domain): array
    {
        $info = $this->runCommand('Domain/Info', ['Domain' => $domain])->getHash();

        $nameservers = [];
        for ($i = 0; ; $i++) {
            $index = 'nameserver_' . $i;

            if (!isset($info[$index])) {
                break;
            }

            $nameservers['ns' . ($i + 1)] = ['host' => $info[$index]];
        }

        return [
            'id' => $info['domain'] ?? $domain,
            'domain' => $info['domain'] ?? $domain,
            'statuses' => array_values(array_filter([$info['domainstatus'] ?? null])),
            'locked' => ($info['registrarlock'] ?? null) === 'ENABLED',
            'auto_renew' => ($info['autorenew'] ?? null) === 'YES',
            'whois_privacy' => in_array($info['privatewhois'] ?? null, ['FULL', 'PARTIAL', 'ENABLED'], true),
            'registrant' => $this->parseContact($info, 'registrant'),
            'billing' => $this->parseContact($info, 'billing'),
            'tech' => $this->parseContact($info, 'technical'),
            'admin' => $this->parseContact($info, 'admin'),
            'ns' => $nameservers,
            'created_at' => $this->formatDate($info['registrationdate'] ?? null),
            'updated_at' => null,
            'expires_at' => $this->formatDate($info['expirationdate'] ?? null),
        ];
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function renew(string $domain, int $period): void
    {
        $this->runCommand('Domain/Renew', [
            'Domain' => $domain,
            'Period' => $period . 'Y',
        ]);
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getRegistrarLockStatus(string $domain): bool
    {
        $result = $this->runCommand('Domain/RegistrarLock/Status', ['Domain' => $domain])->getHash();

        return ($result['registrar_lock_status'] ?? null) === 'LOCKED';
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function setRegistrarLock(string $domain, bool $lock): void
    {
        $this->runCommand(
            $lock ? 'Domain/RegistrarLock/Enable' : 'Domain/RegistrarLock/Disable',
            ['Domain' => $domain]
        );
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function setRenewalMode(string $domain, bool $autoRenew): void
    {
        $this->runCommand('Domain/Update', [
            'Domain' => $domain,
            'AutoRenew' => $autoRenew ? 'YES' : 'NO',
        ]);
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getDomainEppCode(string $domain): ?string
    {
        $info = $this->runCommand('Domain/Info', ['Domain' => $domain])->getHash();

        return ($info['transferauthinfo'] ?? '') ?: null;
    }

    /**
     * Update one of the domain's contacts and return the updated contact.
     *
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function updateContact(string $domain, ContactParams $contact, ContactType $contactType): ?ContactData
    {
        $types = [
            ContactType::REGISTRANT => self::CONTACT_TYPE_REGISTRANT,
            ContactType::ADMIN => self::CONTACT_TYPE_ADMIN,
            ContactType::TECH => self::CONTACT_TYPE_TECH,
            ContactType::BILLING => self::CONTACT_TYPE_BILLING,
        ];

        $type = $types[$contactType->getValue()] ?? null;

        if ($type === null) {
            throw ProvisionFunctionError::create('Unsupported contact type: ' . $contactType->getValue());
        }

        $this->runCommand(
            'Domain/Update',
            array_merge(['Domain' => $domain], $this->transformMonikerContactParams($contact, $type))
        );

        return $this->getDomainInfo($domain)[$contactType->getValue()];
    }

    /**
     * Get the registrant email verification details: email, initiationdate, expirationdate, currentstatus.
     *
     * @return array<string,string>
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getRegistrantVerification(string $domain): array
    {
        return $this->runCommand('Domain/RegistrantVerification/Info', ['Domain' => $domain])->getHash();
    }

    /**
     * Start, or restart, the registrant email verification.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function sendRegistrantVerification(string $domain): void
    {
        $this->runCommand('Domain/RegistrantVerification/Send', ['Domain' => $domain]);
    }

    /**
     * @return GlueRecord[] Hosts (glue records) defined under the domain
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function listGlueRecords(string $domain): array
    {
        $result = $this->runCommand('Domain/Host/List', [
            'Domain' => $domain,
            'CompactList' => 'no',
        ])->getHash();

        $glueRecords = [];

        for ($i = 1; $i <= (int) ($result['total_hosts'] ?? 0); $i++) {
            $hostname = $result['host_' . $i . '_hostname'] ?? null;

            if (!$hostname) {
                continue;
            }

            $ips = [];
            for ($j = 1; $j <= (int) ($result['host_' . $i . '_ipcount'] ?? 0); $j++) {
                $index = 'host_' . $i . '_ip_' . $j;

                if (!empty($result[$index])) {
                    $ips[] = $result[$index];
                }
            }

            $glueRecords[] = GlueRecord::create()
                ->setHostname($hostname)
                ->setIps($ips);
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
    public function setGlueRecord(string $domain, string $hostname, array $ips): void
    {
        $exists = false;

        foreach ($this->listGlueRecords($domain) as $glueRecord) {
            if (strtolower($glueRecord->hostname) === $hostname) {
                $exists = true;
                break;
            }
        }

        $this->runCommand($exists ? 'Domain/Host/Update' : 'Domain/Host/Create', [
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
        $this->runCommand('Domain/Host/Delete', ['Host' => $hostname]);
    }

    /**
     * Change the IPS tag of a .uk domain, transferring it away to the registrar with that tag.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function changeTagDotUk(string $domain, string $newTag): void
    {
        $this->runCommand('Domain/ChangeTag/DotUK', [
            'Domain' => $domain,
            'NewTag' => $newTag,
        ]);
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
            $hash = $response->getHash();

            // Some commands (e.g. Domain/Transfer/Initiate) report the error per product; never fall back to the SDK
            // description, which reads "Command completed successfully" when Moniker sends no message
            $message = $hash['message'] ?? $hash['product_0_message'] ?? 'Unknown error';

            throw ProvisionFunctionError::create(sprintf('Provider API Error: %s', $message))
                ->withData([
                    'response' => $hash,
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
     * @param array<string,string> $info Domain/Info response hash
     * @param string $type Moniker contact type in the response: registrant, admin, technical or billing
     */
    private function parseContact(array $info, string $type): ?ContactData
    {
        $prefix = 'contacts_' . $type . '_';
        $get = static fn (string $field): string => trim((string) ($info[$prefix . $field] ?? ''));

        if ($get('email') === '') {
            return null;
        }

        return ContactData::create([
            'name' => trim($get('firstname') . ' ' . $get('lastname')) ?: null,
            'organisation' => $get('organization') ?: null,
            'email' => $get('email'),
            'phone' => $get('phonenumber') ?: null,
            'address1' => $get('street') ?: null,
            'city' => $get('city') ?: null,
            'state' => $get('state') ?: null,
            'postcode' => $get('postalcode') ?: null,
            'country_code' => Utils::normalizeCountryCode($get('countrycode') ?: null),
        ]);
    }

    /**
     * @param string|null $date Date from the API (the SDK converts Y/m/d to Y-m-d), or n/a
     */
    private function formatDate(?string $date): ?string
    {
        if (empty($date) || strtolower($date) === 'n/a') {
            return null;
        }

        return Utils::formatDate($date);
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

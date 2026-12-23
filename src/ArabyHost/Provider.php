<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\ArabyHost;

use Carbon\Carbon;
use GuzzleHttp\Client;
use libphonenumber\PhoneNumberUtil;
use Throwable;
use Upmind\ProvisionBase\Provider\Contract\ProviderInterface;
use Upmind\ProvisionBase\Provider\DataSet\AboutData;
use Upmind\ProvisionBase\Provider\DataSet\ResultData;
use Upmind\ProvisionProviders\DomainNames\ArabyHost\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\ArabyHost\Helper\ArabyHostApi;
use Upmind\ProvisionProviders\DomainNames\ArabyHost\Helper\ArabyHostException;
use Upmind\ProvisionProviders\DomainNames\Category as DomainNames;
use Upmind\ProvisionProviders\DomainNames\Data\AutoRenewParams;
use Upmind\ProvisionProviders\DomainNames\Data\ContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\ContactResult;
use Upmind\ProvisionProviders\DomainNames\Data\DacDomain;
use Upmind\ProvisionProviders\DomainNames\Data\DacParams;
use Upmind\ProvisionProviders\DomainNames\Data\DacResult;
use Upmind\ProvisionProviders\DomainNames\Data\DisableDnssecParams;
use Upmind\ProvisionProviders\DomainNames\Data\DomainInfoParams;
use Upmind\ProvisionProviders\DomainNames\Data\DomainResult;
use Upmind\ProvisionProviders\DomainNames\Data\EnableDnssecParams;
use Upmind\ProvisionProviders\DomainNames\Data\Enums\ContactType;
use Upmind\ProvisionProviders\DomainNames\Data\EppCodeResult;
use Upmind\ProvisionProviders\DomainNames\Data\EppParams;
use Upmind\ProvisionProviders\DomainNames\Data\GlueRecordsResult;
use Upmind\ProvisionProviders\DomainNames\Data\IpsTagParams;
use Upmind\ProvisionProviders\DomainNames\Data\LockParams;
use Upmind\ProvisionProviders\DomainNames\Data\NameserversResult;
use Upmind\ProvisionProviders\DomainNames\Data\PollParams;
use Upmind\ProvisionProviders\DomainNames\Data\PollResult;
use Upmind\ProvisionProviders\DomainNames\Data\RegisterContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\RegisterDomainParams;
use Upmind\ProvisionProviders\DomainNames\Data\RemoveGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\RenewParams;
use Upmind\ProvisionProviders\DomainNames\Data\ResendVerificationParams;
use Upmind\ProvisionProviders\DomainNames\Data\ResendVerificationResult;
use Upmind\ProvisionProviders\DomainNames\Data\SetGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\StatusResult;
use Upmind\ProvisionProviders\DomainNames\Data\TransferParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateDomainContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateNameserversParams;
use Upmind\ProvisionProviders\DomainNames\Data\VerificationStatusParams;
use Upmind\ProvisionProviders\DomainNames\Data\VerificationStatusResult;
use Upmind\ProvisionProviders\DomainNames\Helper\Utils;

/**
 * ArabyHost domain reseller provider.
 */
class Provider extends DomainNames implements ProviderInterface
{
    private const BASE_URI = 'https://panel.arabyhost.com/api/partner/v1/';

    protected Configuration $configuration;

    protected ?ArabyHostApi $api = null;

    public function __construct(Configuration $configuration)
    {
        $this->configuration = $configuration;
    }

    /**
     * @inheritDoc
     */
    public static function aboutProvider(): AboutData
    {
        return AboutData::create()
            ->setName('ArabyHost')
            ->setDescription('Register, transfer, renew and manage domains with an ArabyHost domain reseller account')
            ->setLogoUrl('https://arabyhost.com/icon-512.png');
    }

    /**
     * @inheritDoc
     */
    public function poll(PollParams $params): PollResult
    {
        $this->errorResult('Operation not supported');
    }

    /**
     * @inheritDoc
     */
    public function domainAvailabilityCheck(DacParams $params): DacResult
    {
        $sld = Utils::normalizeSld($params->sld);
        $tlds = [];

        foreach ($params->tlds as $tld) {
            $tlds[Utils::getDomain($sld, $tld)] = Utils::normalizeTld($tld);
        }

        try {
            $results = $this->api()->check(array_keys($tlds));
        } catch (Throwable $e) {
            $this->handleException($e);
        }

        $domains = [];

        foreach ($tlds as $domain => $tld) {
            $domains[] = $this->createDacDomain((string) $domain, $tld, $results[$domain] ?? []);
        }

        return DacResult::create(['domains' => $domains]);
    }

    /**
     * @inheritDoc
     */
    public function register(RegisterDomainParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);
        $contact = $this->getRegistrant($params->registrant);
        $nameservers = array_values(array_filter($params->nameservers->pluckHosts()));

        if (count($nameservers) < 2) {
            $this->errorResult('At least two nameservers are required');
        }

        try {
            $order = $this->api()->register(
                $domainName,
                (int) $params->renew_years,
                $this->contactToApi($contact),
                $nameservers,
                $params->whois_privacy ?? true
            );

            if ($order['status'] === 'pending') {
                return DomainResult::create()
                    ->setId($domainName)
                    ->setDomain($domainName)
                    ->setStatuses(['registering'])
                    ->setNs($params->nameservers)
                    ->setCreatedAt(null)
                    ->setUpdatedAt(null)
                    ->setExpiresAt(null)
                    ->setOperationStatus(DomainResult::OPERATION_IN_PROGRESS)
                    ->setMessage('Domain registration is in progress');
            }

            return $this->getDomainResult($domainName)->setMessage('Domain registered');
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @inheritDoc
     */
    public function transfer(TransferParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $domain = $this->api()->getDomain($domainName);
        } catch (ArabyHostException $e) {
            if ($e->getErrorCode() !== 'domain_not_found') {
                $this->handleException($e);
            }

            $domain = ['status' => 'gone'];
        }

        if ($domain['status'] === 'transfer_pending') {
            $this->errorResult('Domain transfer is in progress', ['status' => $domain['status']]);
        }

        if ($domain['status'] !== 'gone') {
            return $this->getInfo(DomainInfoParams::create(['sld' => $params->sld, 'tld' => $params->tld]))
                ->setMessage('Domain is active in the registrar account');
        }

        if (empty($params->epp_code)) {
            $this->errorResult('EPP code is required for domain transfer');
        }

        $contact = $this->getRegistrant($params->registrant);

        try {
            $order = $this->api()->transfer(
                $domainName,
                $params->epp_code,
                $this->contactToApi($contact),
                $params->whois_privacy ?? true
            );
        } catch (Throwable $e) {
            $this->handleException($e);
        }

        $this->errorResult('Domain transfer started', ['order_id' => $order['id'], 'status' => $order['status']]);
    }

    /**
     * @inheritDoc
     */
    public function renew(RenewParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $domain = $this->api()->getDomain($domainName);
            $order = $this->api()->renew($domainName, (int) $params->renew_years, (string) $domain['expires_at']);

            if ($order['status'] === 'pending') {
                // Not an error: a second attempt after this order completes would renew the domain twice.
                return $this->getDomainResult($domainName)
                    ->setOperationStatus(DomainResult::OPERATION_IN_PROGRESS)
                    ->setMessage('Domain renewal is in progress');
            }

            return $this->getDomainResult($domainName)->setMessage('Domain renewed');
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @inheritDoc
     */
    public function getInfo(DomainInfoParams $params): DomainResult
    {
        try {
            return $this->getDomainResult(Utils::getDomain($params->sld, $params->tld))->setMessage('Domain info retrieved');
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @inheritDoc
     */
    public function updateRegistrantContact(UpdateDomainContactParams $params): ContactResult
    {
        return $this->updateContact(UpdateContactParams::create([
            'sld' => $params->sld,
            'tld' => $params->tld,
            'contact' => $params->contact,
            'contact_type' => ContactType::REGISTRANT,
        ]));
    }

    /**
     * @inheritDoc
     */
    public function updateContact(UpdateContactParams $params): ContactResult
    {
        // The registrant is the only contact of a domain.
        if (!$params->getContactTypeEnum()->equals(ContactType::REGISTRANT())) {
            $this->errorResult('Operation not supported');
        }

        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $contact = $this->contactToApi($params->contact);
            $this->api()->updateContact($domainName, $contact);

            return ContactResult::create($this->contactFromApi($contact))->setMessage('Contact details updated');
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @inheritDoc
     */
    public function updateNameservers(UpdateNameserversParams $params): NameserversResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $this->api()->updateNameservers($domainName, array_values(array_filter($params->pluckHosts())));

            return NameserversResult::create($this->nameserversFromApi($this->api()->getDomain($domainName)))
                ->setMessage('Nameservers updated');
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @inheritDoc
     */
    public function setLock(LockParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            if ($params->shouldLock()) {
                $this->api()->lock($domainName);
            } else {
                // The API has no separate unlock call.
                $this->api()->getAuthCode($domainName);
            }

            return $this->getDomainResult($domainName)
                ->setMessage($params->shouldLock() ? 'Domain locked' : 'Domain unlocked');
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @inheritDoc
     */
    public function setAutoRenew(AutoRenewParams $params): DomainResult
    {
        // The registrar never renews a domain automatically.
        if ($params->auto_renew) {
            $this->errorResult('Operation not supported');
        }

        return $this->getInfo(DomainInfoParams::create(['sld' => $params->sld, 'tld' => $params->tld]));
    }

    /**
     * @inheritDoc
     */
    public function getEppCode(EppParams $params): EppCodeResult
    {
        try {
            return EppCodeResult::create([
                'epp_code' => $this->api()->getAuthCode(Utils::getDomain($params->sld, $params->tld)),
            ])->setMessage('EPP code retrieved');
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @inheritDoc
     */
    public function updateIpsTag(IpsTagParams $params): ResultData
    {
        $this->errorResult('Operation not supported');
    }

    /**
     * @inheritDoc
     */
    public function getVerificationStatus(VerificationStatusParams $params): VerificationStatusResult
    {
        $this->errorResult('Operation not supported');
    }

    /**
     * @inheritDoc
     */
    public function resendVerificationEmail(ResendVerificationParams $params): ResendVerificationResult
    {
        $this->errorResult('Operation not supported');
    }

    /**
     * @inheritDoc
     */
    public function setGlueRecord(SetGlueRecordParams $params): GlueRecordsResult
    {
        $this->errorResult('Operation not supported');
    }

    /**
     * @inheritDoc
     */
    public function removeGlueRecord(RemoveGlueRecordParams $params): GlueRecordsResult
    {
        $this->errorResult('Operation not supported');
    }

    /**
     * @inheritDoc
     */
    public function enableDnssec(EnableDnssecParams $params): DomainResult
    {
        $this->errorResult('Operation not supported');
    }

    /**
     * @inheritDoc
     */
    public function disableDnssec(DisableDnssecParams $params): DomainResult
    {
        $this->errorResult('Operation not supported');
    }

    /**
     * @inheritDoc
     */
    public function getStatus(DomainInfoParams $params): StatusResult
    {
        try {
            $domain = $this->api()->getDomain(Utils::getDomain($params->sld, $params->tld));
        } catch (ArabyHostException $e) {
            if ($e->getErrorCode() !== 'domain_not_found') {
                $this->handleException($e);
            }

            return StatusResult::create()
                ->setStatus(StatusResult::STATUS_CANCELLED)
                ->setExpiresAt(null)
                ->setRawStatuses([])
                ->setMessage('Domain not found in the registrar account');
        }

        $statuses = [
            'active' => StatusResult::STATUS_ACTIVE,
            'expired' => StatusResult::STATUS_EXPIRED,
        ];

        return StatusResult::create()
            ->setStatus($statuses[$domain['status']] ?? StatusResult::STATUS_UNKNOWN)
            ->setExpiresAt($domain['expires_at'] === null ? null : Carbon::parse($domain['expires_at']))
            ->setRawStatuses([$domain['status']])
            ->setMessage('Domain status retrieved');
    }

    /**
     * @throws ArabyHostException
     */
    private function getDomainResult(string $domainName): DomainResult
    {
        $domain = $this->api()->getDomain($domainName);

        if ($domain['status'] === 'gone') {
            throw new ArabyHostException('domain_not_found');
        }

        $contact = $this->api()->getContact($domainName);

        return DomainResult::create([
            'id' => $domain['domain'],
            'domain' => $domain['domain'],
            'statuses' => [$domain['status']],
            'locked' => $domain['locked'] ?? null,
            'whois_privacy' => $domain['privacy'] ?? null,
            'auto_renew' => false,
            'registrant' => $contact === null ? null : $this->contactFromApi($contact),
            'ns' => $this->nameserversFromApi($domain),
            'created_at' => $this->parseDate($domain['registered_at'] ?? null),
            'updated_at' => null,
            'expires_at' => $this->parseDate($domain['expires_at']),
        ]);
    }

    /**
     * @param mixed[] $result
     */
    private function createDacDomain(string $domain, string $tld, array $result): DacDomain
    {
        $reason = $result['reason'] ?? null;
        $canRegister = ($result['available'] ?? false) === true && $reason === null;

        $descriptions = [
            'not_available' => 'Domain is not available for registration',
            'taken' => 'Domain is already in the registrar account',
            'premium' => 'Premium domains are not supported',
            'tld_unsupported' => 'Domain extension is not supported',
        ];

        return DacDomain::create()
            ->setDomain($domain)
            ->setTld($tld)
            ->setCanRegister($canRegister)
            ->setCanTransfer($reason === 'not_available')
            ->setIsPremium((bool) ($result['premium'] ?? false))
            ->setDescription($canRegister
                ? 'Domain is available'
                : ($descriptions[$reason] ?? 'Domain availability is not known, please try again later'));
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    private function getRegistrant(?RegisterContactParams $registrant): ContactParams
    {
        if (!isset($registrant->register)) {
            $this->errorResult('Registrant contact details are required');
        }

        return $registrant->register;
    }

    /**
     * @return string[]
     */
    private function contactToApi(ContactParams $contact): array
    {
        $phone = PhoneNumberUtil::getInstance()->parse($contact->phone, null);

        return [
            'name' => $contact->name ?: $contact->organisation,
            'email' => $contact->email,
            'phone_cc' => '+' . $phone->getCountryCode(),
            'phone' => PhoneNumberUtil::getInstance()->getNationalSignificantNumber($phone),
            'address' => $contact->address1,
            'city' => $contact->city,
            'zip' => $contact->postcode,
            'country' => Utils::normalizeCountryCode($contact->country_code),
        ];
    }

    /**
     * @param mixed[] $contact
     *
     * @return mixed[]
     */
    private function contactFromApi(array $contact): array
    {
        return [
            'name' => $contact['name'] ?? null,
            'email' => $contact['email'] ?? null,
            'phone' => isset($contact['phone']) ? ($contact['phone_cc'] ?? '') . $contact['phone'] : null,
            'address1' => $contact['address'] ?? null,
            'city' => $contact['city'] ?? null,
            'postcode' => $contact['zip'] ?? null,
            'country_code' => $contact['country'] ?? null,
        ];
    }

    /**
     * @param mixed[] $domain
     *
     * @return array<string,array{host: string}>
     */
    private function nameserversFromApi(array $domain): array
    {
        $nameservers = [];

        foreach (array_slice($domain['nameservers'] ?? [], 0, 5) as $i => $host) {
            $nameservers['ns' . ($i + 1)] = ['host' => $host];
        }

        return $nameservers;
    }

    private function parseDate(?string $date): ?string
    {
        return $date === null ? null : Carbon::parse($date)->format('Y-m-d H:i:s');
    }

    /**
     * @return no-return
     *
     * @throws Throwable
     */
    private function handleException(Throwable $e): void
    {
        if ($e instanceof ArabyHostException) {
            $this->errorResult($e->getMessage(), ['error_code' => $e->getErrorCode()], ['error' => $e->getError()], $e);
        }

        throw $e;
    }

    protected function api(): ArabyHostApi
    {
        return $this->api ??= new ArabyHostApi(new Client([
            'handler' => $this->getGuzzleHandlerStack(),
            'base_uri' => self::BASE_URI,
            'headers' => [
                'Accept' => 'application/json',
                'Accept-Language' => 'en',
                'Authorization' => 'Bearer ' . $this->configuration->api_key,
                'User-Agent' => 'Upmind/ProvisionProviders/DomainNames',
            ],
        ]));
    }
}

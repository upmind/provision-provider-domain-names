<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\InternetBS;

use Carbon\Carbon;
use GuzzleHttp\Client;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Throwable;
use UnexpectedValueException;
use Upmind\ProvisionBase\Provider\Contract\ProviderInterface;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionBase\Provider\DataSet\AboutData;
use Upmind\ProvisionBase\Provider\DataSet\ResultData;
use Upmind\ProvisionProviders\DomainNames\Category as DomainNames;
use Upmind\ProvisionProviders\DomainNames\Data\ContactResult;
use Upmind\ProvisionProviders\DomainNames\Data\DacParams;
use Upmind\ProvisionProviders\DomainNames\Data\DacResult;
use Upmind\ProvisionProviders\DomainNames\Data\DomainInfoParams;
use Upmind\ProvisionProviders\DomainNames\Data\DomainResult;
use Upmind\ProvisionProviders\DomainNames\Data\DisableDnssecParams;
use Upmind\ProvisionProviders\DomainNames\Data\EnableDnssecParams;
use Upmind\ProvisionProviders\DomainNames\Data\Enums\ContactType;
use Upmind\ProvisionProviders\DomainNames\Data\EppCodeResult;
use Upmind\ProvisionProviders\DomainNames\Data\EppParams;
use Upmind\ProvisionProviders\DomainNames\Data\IpsTagParams;
use Upmind\ProvisionProviders\DomainNames\Data\NameserversResult;
use Upmind\ProvisionProviders\DomainNames\Data\RegisterDomainParams;
use Upmind\ProvisionProviders\DomainNames\Data\RenewParams;
use Upmind\ProvisionProviders\DomainNames\Data\LockParams;
use Upmind\ProvisionProviders\DomainNames\Data\PollParams;
use Upmind\ProvisionProviders\DomainNames\Data\PollResult;
use Upmind\ProvisionProviders\DomainNames\Data\AutoRenewParams;
use Upmind\ProvisionProviders\DomainNames\Data\ContactData;
use Upmind\ProvisionProviders\DomainNames\Data\Nameserver;
use Upmind\ProvisionProviders\DomainNames\Data\TransferParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateDomainContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateNameserversParams;
use Upmind\ProvisionProviders\DomainNames\Data\StatusResult;
use Upmind\ProvisionProviders\DomainNames\InternetBS\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\Helper\Utils;
use Upmind\ProvisionProviders\DomainNames\InternetBS\Helper\InternetBSApi;
use Upmind\ProvisionProviders\DomainNames\Data\VerificationStatusParams;
use Upmind\ProvisionProviders\DomainNames\Data\VerificationStatusResult;
use Upmind\ProvisionProviders\DomainNames\Data\ResendVerificationParams;
use Upmind\ProvisionProviders\DomainNames\Data\ResendVerificationResult;
use Upmind\ProvisionProviders\DomainNames\Data\SetGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\RemoveGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\GlueRecordsResult;

/**
 * InternetBS provider.
 */
class Provider extends DomainNames implements ProviderInterface
{
    /**
     * Domain/Info statuses of a domain that is in the account, i.e. a completed transfer.
     */
    protected const TRANSFER_COMPLETE_STATUSES = [
        'REGISTERED',
        'REGISTRAR LOCKED',
        'PENDING TRADE',
        'ON HOLD',
        'EXPIRED',
    ];

    protected Configuration $configuration;

    /**
     * @var InternetBSApi|null The API instance for interacting with InternetBS
     */
    protected $api;

    public function __construct(Configuration $configuration)
    {
        $this->configuration = $configuration;
    }

    public static function aboutProvider(): AboutData
    {
        return AboutData::create()
            ->setName('InternetBS')
            ->setDescription('Register, transfer, and manage InternetBS domain names')
            ->setLogoUrl('https://api.upmind.io/images/logos/provision/internetbs-logo@2x.png');
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function poll(PollParams $params): PollResult
    {
        throw $this->errorResult('Operation not supported');
    }

    /**
     * @throws \Throwable
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     * @throws \Throwable
     */
    public function domainAvailabilityCheck(DacParams $params): DacResult
    {
        $sld = Utils::normalizeSld($params->sld);

        $domains = array_map(
            static fn ($tld) => $sld . "." . Utils::normalizeTld($tld),
            $params->tlds
        );

        $dacDomains = $this->api()->checkMultipleDomains($domains);

        /** @var DacResult */
        return DacResult::create([
            'domains' => $dacDomains,
        ]);
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     * @throws \Throwable
     */
    public function register(RegisterDomainParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        $this->checkRegisterParams($params);

        $checkResult = $this->api()->checkMultipleDomains([$domainName]);

        if (count($checkResult) < 1) {
            $this->errorResult('Empty domain availability check result');
        }

        if (!$checkResult[0]->can_register) {
            $this->errorResult('This domain is not available to register');
        }

        $contacts = [
            InternetBSApi::CONTACT_TYPE_REGISTRANT => $params->registrant->register,
            InternetBSApi::CONTACT_TYPE_ADMIN => $params->admin->register,
            InternetBSApi::CONTACT_TYPE_TECH => $params->tech->register,
            InternetBSApi::CONTACT_TYPE_BILLING => $params->billing->register,
        ];

        try {
            $this->api()->register(
                $domainName,
                intval($params->renew_years),
                $contacts,
                $params->nameservers->pluckHosts(),
            );

            return $this->_getInfo($domainName, sprintf('Domain %s was registered successfully!', $domainName));
        } catch (\Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    private function checkRegisterParams(RegisterDomainParams $params): void
    {
        if (!Arr::has($params, 'registrant.register')) {
            throw $this->errorResult('Registrant contact data is required!');
        }

        if (!Arr::has($params, 'tech.register')) {
            throw $this->errorResult('Tech contact data is required!');
        }

        if (!Arr::has($params, 'admin.register')) {
            throw $this->errorResult('Admin contact data is required!');
        }

        if (!Arr::has($params, 'billing.register')) {
            throw $this->errorResult('Billing contact data is required!');
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     * @throws \Throwable
     */
    public function transfer(TransferParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        $eppCode = $params->epp_code ?: '0000';

        try {
            $domainInfo = $this->api()->getDomainInfo($domainName);
        } catch (ProvisionFunctionError $e) {
            if (!$this->errorIsDomainNotFound($e)) {
                throw $e;
            }

            $domainInfo = null; // not in the account: initiate the transfer below
        } catch (Throwable $e) {
            // e.g. a timeout: do not initiate a paid transfer
            $this->handleException($e);
        }

        if ($domainInfo !== null) {
            $status = strtoupper((string)($domainInfo['statuses'][0] ?? ''));

            // Domain/Info succeeds while a transfer is pending, without contacts, nameservers or dates
            if ($status === 'PENDING TRANSFER') {
                $this->errorResult(
                    'Domain transfer in progress',
                    array_merge(['statuses' => $domainInfo['statuses']], $this->getTransferStatus($domainName))
                );
            }

            // e.g. an outgoing transfer or a pending registration
            if (!in_array($status, static::TRANSFER_COMPLETE_STATUSES, true)) {
                $this->errorResult(
                    sprintf('Domain transfer not complete: unexpected domain status %s', $status ?: 'N/A'),
                    ['statuses' => $domainInfo['statuses']]
                );
            }

            return DomainResult::create($domainInfo)->setMessage('Domain active in registrar account');
        }

        if (!Arr::has($params, 'registrant.register')) {
            $this->errorResult('Registrant contact data is required!');
        }

        $contacts = array_filter([
            InternetBSApi::CONTACT_TYPE_REGISTRANT => $params->registrant->register ?? null,
            InternetBSApi::CONTACT_TYPE_ADMIN => $params->admin->register ?? null,
            InternetBSApi::CONTACT_TYPE_TECH => $params->tech->register ?? null,
            InternetBSApi::CONTACT_TYPE_BILLING => $params->billing->register ?? null,
        ]);

        try {
            $transacId = $this->api()->initiateTransfer(
                $domainName,
                $eppCode,
                $contacts,
            );

            throw $this->errorResult(sprintf('Transfer for %s domain successfully created!', $domainName), [
                'transaction_id' => $transacId
            ]);
        } catch (\Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     * @throws \Throwable
     */
    public function renew(RenewParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $this->api()->renew($domainName, intval($params->renew_years));
            return $this->_getInfo($domainName, sprintf('Renewal for %s domain was successful!', $domainName));
        } catch (\Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     * @throws \Throwable
     */
    public function getInfo(DomainInfoParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            return $this->_getInfo($domainName, 'Domain data obtained');
        } catch (\Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @inheritDoc
     */
    public function enableDnssec(EnableDnssecParams $params): DomainResult
    {
        $this->errorResult('Operation not supported', $params);
    }

    /**
     * @inheritDoc
     */
    public function disableDnssec(DisableDnssecParams $params): DomainResult
    {
        $this->errorResult('Operation not supported', $params);
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     * @throws \Throwable
     */
    public function updateRegistrantContact(UpdateDomainContactParams $params): ContactResult
    {
        return $this->updateContact(UpdateContactParams::create([
            'sld' => $params->sld,
            'tld' => $params->tld,
            'contact' => $params->contact,
            'contact_type' => ContactType::REGISTRANT()->getValue(),
        ]));
    }

    /**
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     * @throws \Throwable
     */
    public function updateContact(UpdateContactParams $params): ContactResult
    {
        try {
            $contactType = $params->getContactTypeEnum();
        } catch (UnexpectedValueException $ex) {
            $this->errorResult('Invalid contact type: ' . $params->contact_type);
        }

        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $contact = $this->api()->updateContact($domainName, $params->contact, $contactType);

            /** @var ContactResult */
            return ContactResult::create($contact);
        } catch (\Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     * @throws \Throwable
     */
    public function updateNameservers(UpdateNameserversParams $params): NameserversResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $result = $this->api()->updateNameservers(
                $domainName,
                $params->pluckHosts(),
            );

            return $result
                ->setMessage(sprintf('Name servers for %s domain were updated!', $domainName));
        } catch (\Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     * @throws \Throwable
     */
    public function setLock(LockParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);
        $lock = !!$params->lock;

        try {
            $currentLockStatus = $this->api()->getRegistrarLockStatus($domainName);
            if (!$lock && !$currentLockStatus) {
                return $this->_getInfo($domainName, sprintf('Domain %s already unlocked', $domainName));
            }

            if ($lock && $currentLockStatus) {
                return $this->_getInfo($domainName, sprintf('Domain %s already locked', $domainName));
            }

            $this->api()->setRegistrarLock($domainName, $lock);

            return $this->_getInfo($domainName, sprintf("Lock %s!", $lock ? 'enabled' : 'disabled'));
        } catch (\Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     * @throws \Throwable
     */
    public function setAutoRenew(AutoRenewParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        $autoRenew = !!$params->auto_renew;

        try {
            $this->api()->setRenewalMode($domainName, $autoRenew);

            return $this->_getInfo($domainName, 'Auto-renew mode updated');
        } catch (\Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     * @throws \Throwable
     */
    public function getEppCode(EppParams $params): EppCodeResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $eppCode = $this->api()->getDomainEppCode($domainName);

            if (!$eppCode) {
                $this->errorResult('Unable to obtain EPP code for this domain!');
            }

            /** @var EppCodeResult */
            return EppCodeResult::create([
                'epp_code' => $eppCode,
            ])->setMessage('EPP/Auth code obtained');
        } catch (\Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * Change the IPS tag of a .uk domain. This transfers the domain away to the registrar with the given tag.
     *
     * @throws \Throwable
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function updateIpsTag(IpsTagParams $params): ResultData
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        if (Utils::getRootTld($params->tld) !== 'uk') {
            $this->errorResult('IPS tag can only be changed for .uk domains');
        }

        try {
            $this->api()->changeTagDotUk($domainName, $params->ips_tag);

            return $this->okResult(sprintf('IPS tag for domain %s has been changed!', $domainName));
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws \Throwable
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getVerificationStatus(VerificationStatusParams $params): VerificationStatusResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $result = $this->api()->getRegistrantVerification($domainName);

            $status = mb_strtolower((string)($result['currentstatus'] ?? '')) ?: 'unknown';
            $deadline = !empty($result['expirationdate']) ? Utils::formatDate($result['expirationdate']) : null;

            return VerificationStatusResult::create([
                'icann_verification_status' => $status,
                'verification_deadline' => $deadline,
                'provider_specific_data' => array_diff_key($result, array_flip(['transactid', 'status'])),
            ]);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws \Throwable
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function resendVerificationEmail(ResendVerificationParams $params): ResendVerificationResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $this->api()->sendRegistrantVerification($domainName);

            return ResendVerificationResult::create([
                'success' => true,
                'message' => 'Verification email sent successfully',
            ]);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws \Throwable
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function setGlueRecord(SetGlueRecordParams $params): GlueRecordsResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);
        $hostname = $this->getGlueRecordHostname($params->hostname, $domainName);

        $ips = array_values(array_unique(array_filter([
            $params->ip_1,
            $params->ip_2,
            $params->ip_3,
            $params->ip_4,
        ])));

        try {
            $this->api()->setGlueRecord($domainName, $hostname, $ips);

            return GlueRecordsResult::create()
                ->setGlueRecords($this->api()->listGlueRecords($domainName))
                ->setMessage(sprintf('Glue record %s set', $hostname));
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @throws \Throwable
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function removeGlueRecord(RemoveGlueRecordParams $params): GlueRecordsResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);
        $hostname = $this->getGlueRecordHostname($params->hostname, $domainName);

        try {
            $this->api()->removeGlueRecord($hostname);

            return GlueRecordsResult::create()
                ->setGlueRecords($this->api()->listGlueRecords($domainName))
                ->setMessage(sprintf('Glue record %s removed', $hostname));
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * There is no domain history, so a domain which is not in the account has an unknown status.
     *
     * @throws \Throwable
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getStatus(DomainInfoParams $params): StatusResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $statuses = $this->api()->getRegistryStatuses($domainName);
            $expiryDate = $this->api()->getDomainInfo($domainName)['expires_at'];
        } catch (ProvisionFunctionError $e) {
            if (!$this->errorIsDomainNotFound($e)) {
                throw $e;
            }

            return StatusResult::create()
                ->setStatus(StatusResult::STATUS_UNKNOWN)
                ->setExpiresAt(null)
                ->setExtra(['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            $this->handleException($e);
        }

        $expiresAt = $expiryDate ? Utils::parseDate($expiryDate) : null;

        if (in_array('pendingDelete', $statuses, true)) {
            // queued for deletion, will be released to the registry
            $status = StatusResult::STATUS_CANCELLED;
        } elseif (in_array('redemptionPeriod', $statuses, true) || ($expiresAt !== null && $expiresAt->isPast())) {
            // expired; can still be restored during redemption
            $status = StatusResult::STATUS_EXPIRED;
        } else {
            $status = StatusResult::STATUS_ACTIVE;
        }

        return StatusResult::create()
            ->setStatus($status)
            ->setExpiresAt($expiresAt)
            ->setRawStatuses($statuses);
    }

    /**
     * @return no-return
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    protected function handleException(Throwable $e): void
    {
        if (!$e instanceof ProvisionFunctionError) {
            $e = new ProvisionFunctionError('Unexpected Provider Error', $e->getCode(), $e);
        }

        /** @var \Upmind\ProvisionBase\Exception\ProvisionFunctionError $e */
        throw $e;
    }

    protected function api(): InternetBSApi
    {
        if (isset($this->api)) {
            return $this->api;
        }

        $client = new Client([
            'headers' => [
                'User-Agent' => 'Upmind/ProvisionProviders/DomainNames/InternetBSApi',
            ],
            'connect_timeout' => 10,
            'timeout' => 60,
            'verify' => !$this->configuration->isSandbox(),
            'handler' => $this->getGuzzleHandlerStack(boolval($this->configuration->debug)),
        ]);

        return $this->api = new InternetBSApi($client, $this->configuration);
    }

    /**
     * Domains which are not in the account are reported as "permission is not granted".
     */
    protected function errorIsDomainNotFound(Throwable $e): bool
    {
        return Str::contains(mb_strtolower($e->getMessage()), ['permission is not granted', 'does not exist']);
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    private function _getInfo(string $domainName, string $message): DomainResult
    {
        $domainInfo = $this->api()->getDomainInfo($domainName);

        return DomainResult::create($domainInfo)->setMessage($message);
    }

    /**
     * Latest transfer status, e.g. "Pending Execution" or "Pending refund" for a cancelled transfer.
     *
     * Empty if the transfer history is not available.
     *
     * @return array<string,string>
     */
    private function getTransferStatus(string $domainName): array
    {
        try {
            $latest = $this->api()->getLatestTransferHistory($domainName);
        } catch (Throwable $e) {
            return [];
        }

        return array_filter([
            'transfer_status' => $latest['statusmessage'] ?? null,
            'transfer_status_date' => isset($latest['date'])
                ? trim($latest['date'] . ' ' . ($latest['time'] ?? ''))
                : null,
        ]);
    }

    /**
     * Lowercase the glue record hostname and scope it to the domain (e.g. "ns1" => "ns1.example.com").
     */
    private function getGlueRecordHostname(string $hostname, string $domainName): string
    {
        $hostname = mb_strtolower(trim($hostname, '.'));

        if ($hostname !== $domainName && !Str::endsWith($hostname, '.' . $domainName)) {
            $hostname .= '.' . $domainName;
        }

        return $hostname;
    }
}

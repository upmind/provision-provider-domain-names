<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\CentralNicReseller;

use Carbon\Carbon;
use ErrorException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Metaregistrar\EPP\eppException;
use Throwable;
use UnexpectedValueException;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionBase\Provider\Contract\ProviderInterface;
use Upmind\ProvisionBase\Provider\DataSet\AboutData;
use Upmind\ProvisionBase\Provider\DataSet\ResultData;
use Upmind\ProvisionProviders\DomainNames\Category as DomainNames;
use Upmind\ProvisionProviders\DomainNames\CentralNicReseller\Helper\EppHelper;
use Upmind\ProvisionProviders\DomainNames\CentralNicReseller\Helper\CentralNicResellerApi;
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
use Upmind\ProvisionProviders\DomainNames\Data\Nameserver;
use Upmind\ProvisionProviders\DomainNames\Data\TransferParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateDomainContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateNameserversParams;
use Upmind\ProvisionProviders\DomainNames\Data\StatusResult;
use Upmind\ProvisionProviders\DomainNames\CentralNicReseller\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\Helper\Utils;
use Upmind\ProvisionProviders\DomainNames\CentralNicReseller\EppExtension\EppConnection;

use Upmind\ProvisionProviders\DomainNames\Data\VerificationStatusParams;
use Upmind\ProvisionProviders\DomainNames\Data\VerificationStatusResult;
use Upmind\ProvisionProviders\DomainNames\Data\ResendVerificationParams;
use Upmind\ProvisionProviders\DomainNames\Data\ResendVerificationResult;
use Upmind\ProvisionProviders\DomainNames\Data\SetGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\RemoveGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\GlueRecordsResult;

/**
 * CentralNicReseller provider.
 */
class Provider extends DomainNames implements ProviderInterface
{
    protected Configuration $configuration;
    protected ?EppConnection $connection = null;

    protected ?EppHelper $epp = null;
    protected ?CentralNicResellerApi $api = null;

    private const MAX_CUSTOM_NAMESERVERS = 13;

    public function __construct(Configuration $configuration)
    {
        $this->configuration = $configuration;
    }

    /**
     * @throws \Metaregistrar\EPP\eppException
     */
    public function __destruct()
    {
        if (isset($this->connection) && $this->connection->isLoggedin()) {
            $this->connection->logout();
        }
    }

    public static function aboutProvider(): AboutData
    {
        return AboutData::create()
            ->setName('CentralNic Reseller')
            ->setLogoUrl('https://api.upmind.io/images/logos/provision/centralnic-reseller-logo.png')
            ->setDescription(
                'Register, transfer, renew and manage over 1,100 TLDs with CentralNicReseller'
                . ' (formerly RRPproxy) domains'
            );
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function poll(PollParams $params): PollResult
    {
        $since = $params->after_date ? Carbon::parse($params->after_date) : null;

        try {
            $poll = $this->epp()->poll(intval($params->limit), $since);

            /** @var \Upmind\ProvisionProviders\DomainNames\Data\PollResult */
            return PollResult::create($poll);
        } catch (eppException $e) {
            $this->_eppExceptionHandler($e);
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function domainAvailabilityCheck(DacParams $params): DacResult
    {
        $tlds = $this->filterCheckableTlds($params->tlds);

        if (empty($tlds)) {
            return DacResult::create(['domains' => []]);
        }

        $domains = array_map(fn($tld) => Utils::getDomain($params->sld, $tld), $tlds);

        try {
            $dacDomains = $this->epp()->checkMultipleDomains($domains);

            return DacResult::create([
                'domains' => $dacDomains,
            ]);
        } catch (eppException $e) {
            $this->_eppExceptionHandler($e);
        }
    }

    /**
     * @param string[] $tlds
     *
     * @return string[] Only TLDs which can be reliably checked for availability
     */
    protected function filterCheckableTlds(array $tlds): array
    {
        /**
         * Without leading dot, to align with Utils::getRootTld().
         */
        $uncheckableRootTlds = [
            'ke', // CNR mistakenly reports registered .co.ke domains as available - 2026-08
        ];

        return array_values(
            array_filter($tlds, function ($tld) use ($uncheckableRootTlds) {
                return !in_array(Utils::getRootTld($tld), $uncheckableRootTlds);
            })
        );
    }

    /**
     * @throws \Exception
     * @throws \Metaregistrar\EPP\eppException
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function register(RegisterDomainParams $params): DomainResult
    {
        $domainName = Utils::getDomain(
            Utils::normalizeSld($params->sld),
            Utils::normalizeTld($params->tld)
        );

        $checkResult = $this->epp()->checkMultipleDomains([$domainName]);

        if (count($checkResult) < 1) {
            $this->errorResult('Empty domain availability check result');
        }

        if (!$checkResult[0]->can_register) {
            $this->errorResult('This domain is not available to register');
        }

        //$contactIds = $this->getRegisterContactIds($params);

        /** @var Nameserver[] $nameServers */
        $nameServers = [];
        for ($i = 1; $i <= self::MAX_CUSTOM_NAMESERVERS; $i++) {
            if (Arr::has($params, 'nameservers.ns' . $i)) {
                $nameServers['nameserver' . ($i - 1)] = Arr::get($params, 'nameservers.ns' . $i)->host;
            }
        }

        try {
            $this->api()->register(
                $domainName,
                intval($params->renew_years),
                $nameServers,
                $params->registrant,
                $params->admin,
                $params->tech,
                $params->billing
            );

            return $this->_getInfo($domainName, sprintf('Domain %s was registered successfully!', $domainName));
        } catch (ProvisionFunctionError $e) {
            // Handle specific ProvisionFunctionError if needed
            $this->errorResult(
                sprintf('Domain %s registration  error: %s', $domainName, $e->getMessage()),
                $e->getData(),
                array_merge($e->getDebug(), $params->toArray()),
                $e
            );
        } catch (eppException $e) {
            $this->_eppExceptionHandler($e);
        }
    }

    /**
     * @throws \Exception
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function transfer(TransferParams $params): DomainResult
    {
        $domainName = Utils::getDomain(
            Utils::normalizeSld($params->sld),
            Utils::normalizeTld($params->tld)
        );

        $eppCode = $params->epp_code ?: null;

        try {
            return $this->_getInfo($domainName, 'Domain active in registrar account');
        } catch (eppException $e) {
            // initiate transfer ...
        }

        try {
            $transferId = $this->api()->initiateTransfer(
                $domainName,
                intval($params->renew_years),
                $eppCode,
                $params->registrant ?? null,
                $params->admin ?? null,
                $params->tech ?? null,
                $params->billing ?? null
            );

            $this->errorResult(sprintf('Transfer for %s domain successfully initiated!', $domainName), [
                'transfer_id' => $transferId
            ]);
        } catch (eppException $e) {
            $this->_eppExceptionHandler($e);
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function renew(RenewParams $params): DomainResult
    {
        $domainName = Utils::getDomain(
            Utils::normalizeSld($params->sld),
            Utils::normalizeTld($params->tld)
        );

        $period = intval($params->renew_years);

        try {
            $this->epp()->renew($domainName, $period);

            return $this->_getInfo($domainName, sprintf('Renewal for %s domain was successful!', $domainName));
        } catch (ProvisionFunctionError $e) {
            // Handle specific ProvisionFunctionError if needed
            $this->errorResult(
                sprintf('Domain %s renewal  error: %s', $domainName, $e->getMessage()),
                $e->getData(),
                array_merge($e->getDebug(), $params->toArray()),
                $e
            );
        } catch (eppException $e) {
            $this->_eppExceptionHandler($e);
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getInfo(DomainInfoParams $params): DomainResult
    {
        $domainName = Utils::getDomain(
            Utils::normalizeSld($params->sld),
            Utils::normalizeTld($params->tld)
        );

        try {
            return $this->_getInfo($domainName);
        } catch (ProvisionFunctionError $e) {
            // Handle specific ProvisionFunctionError if needed
            $this->errorResult(
                sprintf('Domain %s get info  error: %s', $domainName, $e->getMessage()),
                $e->getData(),
                array_merge($e->getDebug(), $params->toArray()),
                $e
            );
        } catch (eppException $e) {
            $this->_eppExceptionHandler($e);
        }
    }

    /**
     * @throws \Metaregistrar\EPP\eppException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function _getInfo(string $domain, $msg = 'Domain data obtained'): DomainResult
    {
        $domainInfo = $this->epp()->getDomainInfo($domain);

        return DomainResult::create($domainInfo, false)->setMessage($msg);
    }

    /**
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function updateRegistrantContact(UpdateDomainContactParams $params): ContactResult
    {
        return $this->updateContact(UpdateContactParams::create([
            'sld' => $params->sld,
            'tld' => $params->tld,
            'contact' => $params->contact,
            'contact_type' => ContactType::REGISTRANT()->getValue()
        ]));
    }

    /**
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function updateContact(UpdateContactParams $params): ContactResult
    {
        try {
            $contactType = $params->getContactTypeEnum();
        } catch (UnexpectedValueException $ex) {
            $this->errorResult('Invalid contact type: ' . $params->contact_type);
        }

        try {
            $contact = $this->epp()->updateContact(
                Utils::getDomain($params->sld, $params->tld),
                $params->contact,
                $contactType
            );

            return ContactResult::create($contact);
        } catch (eppException $e) {
            $this->_eppExceptionHandler($e);
        }
    }

    /**
     * @throws \Exception
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function updateNameservers(UpdateNameserversParams $params): NameserversResult
    {
        $sld = Utils::normalizeSld($params->sld);
        $tld = Utils::normalizeTld($params->tld);

        $domainName = Utils::getDomain($sld, $tld);

        $nameServers = [];

        for ($i = 1; $i <= self::MAX_CUSTOM_NAMESERVERS; $i++) {
            if (Arr::has($params, 'ns' . $i)) {
                $nameServers[] = Arr::get($params, 'ns' . $i);
            }
        }

        try {
            $this->api()->updateNameservers($domainName, $params->pluckHosts());

            /** @var \Illuminate\Support\Collection $hostsCollection */
            $hostsCollection = collect($params->pluckHosts());
            $result = $hostsCollection->mapWithKeys(fn ($ns, $i) => ['ns' . ($i + 1) => ['host' => $ns]]);

            return NameserversResult::create($result)
                ->setMessage(sprintf('Name servers for %s domain were updated!', $domainName));
        } catch (eppException $e) {
            $this->_eppExceptionHandler($e);
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function setLock(LockParams $params): DomainResult
    {
        $domainName = Utils::getDomain(
            Utils::normalizeSld($params->sld),
            Utils::normalizeTld($params->tld)
        );

        $lock = !!$params->lock;

        try {
            $currentLockStatuses = $this->epp()->getRegistrarLockStatuses($domainName);
            $lockedStatuses = $this->epp()->getLockedStatuses();

            $addStatuses = [];
            $removeStatuses = [];

            if ($lock) {
                if (!$addStatuses = array_diff($lockedStatuses, $currentLockStatuses)) {
                    return $this->_getInfo($domainName, sprintf('Domain %s already locked', $domainName));
                }
            } else {
                if (!$removeStatuses = array_intersect($lockedStatuses, $currentLockStatuses)) {
                    return $this->_getInfo($domainName, sprintf('Domain %s already unlocked', $domainName));
                }
            }

            $this->epp()->setRegistrarLock($domainName, $addStatuses, $removeStatuses);

            return $this->_getInfo($domainName, sprintf("Lock %s!", $lock ? 'enabled' : 'disabled'));
        } catch (eppException $e) {
            $this->_eppExceptionHandler($e);
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function setAutoRenew(AutoRenewParams $params): DomainResult
    {
        $domainName = Utils::getDomain(
            Utils::normalizeSld($params->sld),
            Utils::normalizeTld($params->tld)
        );

        $autoRenew = !!$params->auto_renew;

        try {
            $this->epp()->setRenewalMode($domainName, $autoRenew);

            return $this->_getInfo($domainName, 'Auto-renew mode updated');
        } catch (eppException $e) {
            $this->_eppExceptionHandler($e);
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getEppCode(EppParams $params): EppCodeResult
    {
        $domainName = Utils::getDomain(
            Utils::normalizeSld($params->sld),
            Utils::normalizeTld($params->tld)
        );

        try {
            $eppCode = $this->epp()->getDomainEppCode($domainName);

            return EppCodeResult::create([
                'epp_code' => $eppCode,
            ])->setMessage('EPP/Auth code obtained');
        } catch (eppException $e) {
            $this->_eppExceptionHandler($e);
        }
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function updateIpsTag(IpsTagParams $params): ResultData
    {
        $this->errorResult('Not implemented');
    }

    /**
     * @return no-return
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    private function _eppExceptionHandler(eppException $exception, array $data = [], array $debug = []): void
    {
        $data['error_reason'] = $exception->getReason();
        $data['error_code'] = $exception->getCode();

        if ($response = $exception->getResponse()) {
            $debug['response_xml'] = $response->saveXML();
        }

        switch ($exception->getCode()) {
            case 2001:
                $errorMessage = 'Invalid request data';
                break;
            case 2201:
                $errorMessage = 'Permission denied';
                break;
            default:
                $errorMessage = $exception->getMessage();
        }

        $this->errorResult(sprintf('Registry Error: %s', $errorMessage), $data, $debug, $exception);
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    protected function connect(): EppConnection
    {
        try {
            if (!isset($this->connection) || !$this->connection->isConnected() || !$this->connection->isLoggedin()) {
                $connection = new EppConnection();
                $connection->setPsrLogger($this->getLogger());

                // Set connection data
                $connection->setHostname($this->resolveAPIURL());
                $connection->setPort($this->resolveAPIPort());
                $connection->setUsername($this->configuration->username);
                $connection->setPassword($this->configuration->password);

                $connection->login();

                return $this->connection = $connection;
            }

            return $this->connection;
        } catch (eppException $e) {
            switch ($e->getCode()) {
                case 2200:
                case 2001:
                    $errorMessage = 'Authentication error; check credentials';
                    break;
                default:
                    $errorMessage = 'Unexpected provider connection error';
            }

            $this->errorResult(trim(sprintf('%s %s', $e->getCode() ?: null, $errorMessage)), [], [], $e);
        } catch (ErrorException $e) {
            $this->errorResult('Unexpected provider connection error', [], [], $e);
        }
    }

    private function epp(): EppHelper
    {
        if (isset($this->epp)) {
            return $this->epp;
        }

        $this->connect();

        return $this->epp ??= new EppHelper($this->connection, $this->configuration);
    }

    private function resolveAPIURL(): string
    {
        return $this->configuration->isSandbox()
            ? 'ssl://epp-ote.rrpproxy.net'
            : 'ssl://epp.rrpproxy.net';
    }

    private function resolveAPIPort(): int
    {
        return $this->configuration->isSandbox()
            ? 1700
            : 700;
    }

    /**
     * @throws \Exception
     */
    protected function api(): CentralNicResellerApi
    {
        if (isset($this->api)) {
            return $this->api;
        }

        return $this->api ??= new CentralNicResellerApi($this->configuration, $this->getLogger());
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getVerificationStatus(VerificationStatusParams $params): VerificationStatusResult
    {
        $this->errorResult('Operation not supported', $params);
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function resendVerificationEmail(ResendVerificationParams $params): ResendVerificationResult
    {
        $this->errorResult('Operation not supported', $params);
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function setGlueRecord(SetGlueRecordParams $params): GlueRecordsResult
    {
        $this->errorResult('Operation not supported', $params);
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function removeGlueRecord(RemoveGlueRecordParams $params): GlueRecordsResult
    {
        $this->errorResult('Operation not supported', $params);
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
     * Get domain status using HTTP API with StatusDomainHistory fallback.
     *
     * Uses StatusDomain for active domains and StatusDomainHistory for deleted domains.
     * StatusDomainHistory provides authoritative deletion reasons (like OpenSRS's GET_DELETED_DOMAINS).
     *
     * @see https://kb.centralnicreseller.com/api/api-command/StatusDomain
     * @see https://kb.centralnicreseller.com/api/api-command/StatusDomainHistory
     *
     * @inheritDoc
     */
    public function getStatus(DomainInfoParams $params): StatusResult
    {
        $domainName = Utils::getDomain(
            Utils::normalizeSld($params->sld),
            Utils::normalizeTld($params->tld)
        );

        try {
            // Use HTTP API StatusDomain command to get domain info
            $response = $this->api()->statusDomain($domainName);

            $statuses = $response['PROPERTY']['STATUS'] ?? [];
            $expiresAt = isset($response['PROPERTY']['PAIDUNTILDATE'][0])
                ? Carbon::parse($response['PROPERTY']['PAIDUNTILDATE'][0])
                : null;

            // Check status codes for non-active states
            // pendingDelete = domain queued for deletion, will be released to registry
            if ($this->hasAnyStatus($statuses, ['pendingDelete'])) {
                return StatusResult::create()
                    ->setStatus(StatusResult::STATUS_CANCELLED)
                    ->setExpiresAt($expiresAt)
                    ->setRawStatuses($statuses);
            }

            // redemptionPeriod = domain expired, in grace period (can still be restored)
            if ($this->hasAnyStatus($statuses, ['redemptionPeriod'])) {
                return StatusResult::create()
                    ->setStatus(StatusResult::STATUS_EXPIRED)
                    ->setExpiresAt($expiresAt)
                    ->setRawStatuses($statuses);
            }

            // Check expiration date
            if ($expiresAt !== null && $expiresAt->isPast()) {
                return StatusResult::create()
                    ->setStatus(StatusResult::STATUS_EXPIRED)
                    ->setExpiresAt($expiresAt)
                    ->setRawStatuses($statuses);
            }

            return StatusResult::create()
                ->setStatus(StatusResult::STATUS_ACTIVE)
                ->setExpiresAt($expiresAt)
                ->setRawStatuses($statuses);

        } catch (ProvisionFunctionError $e) {
            if (!$this->errorIsDomainNotFound($e)) {
                // something else went wrong
                throw $e;
            }

            // Domain not found in account - use StatusDomainHistory for authoritative deletion reason
            try {
                $history = $this->api()->statusDomainHistory($domainName);

                $transferOutDate = (new Collection($history['PROPERTY']['REGISTRARTRANSFERDATE'] ?? []))
                    ->filter()
                    ->first();
                $deletedDate = (new Collection($history['PROPERTY']['DELETEDDATE'] ?? []))
                    ->filter()
                    ->first();

                if ($transferOutDate) {
                    return StatusResult::create()
                        ->setStatus(StatusResult::STATUS_TRANSFERRED_AWAY)
                        ->setExpiresAt(null)
                        ->setExtra(['transfer_date' => $transferOutDate, 'history' => $history['PROPERTY'] ?? []]);
                }

                if ($deletedDate) {
                    return StatusResult::create()
                        ->setStatus(StatusResult::STATUS_CANCELLED)
                        ->setExpiresAt(null)
                        ->setExtra(['delete_date' => $deletedDate, 'history' => $history['PROPERTY'] ?? []]);
                }

                return StatusResult::create()
                    ->setStatus(StatusResult::STATUS_UNKNOWN)
                    ->setExpiresAt(null)
                    ->setExtra(['history' => $history['PROPERTY'] ?? []]);
            } catch (ProvisionFunctionError $historyException) {
                if (!$this->errorIsDomainNotFound($historyException)) {
                    // something else went wrong - fail with original domain status exception
                    throw $e;
                }

                // No history found either - domain never existed or data not available
                return StatusResult::create()
                    ->setStatus(StatusResult::STATUS_UNKNOWN)
                    ->setExpiresAt(null)
                    ->setExtra(['error' => $historyException->getMessage()]);
            }
        }
    }

    protected function errorIsDomainNotFound(Throwable $e): bool
    {
        return Str::contains(strtolower($e->getMessage()), 'entity reference not found');
    }

    /**
     * Check if statuses array contains any of the given status codes.
     *
     * @param string[] $statuses
     * @param string[] $checkFor
     */
    protected function hasAnyStatus(array $statuses, array $checkFor): bool
    {
        return !empty(array_intersect($statuses, $checkFor));
    }
}

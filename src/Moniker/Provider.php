<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Moniker;

use Illuminate\Support\Str;
use Throwable;
use UnexpectedValueException;
use Upmind\ProvisionBase\Exception\ProvisionFunctionError;
use Upmind\ProvisionBase\Provider\DataSet\AboutData;
use Upmind\ProvisionBase\Provider\DataSet\ResultData;
use Upmind\ProvisionProviders\DomainNames\CentralNicReseller\EppExtension\EppConnection;
use Upmind\ProvisionProviders\DomainNames\CentralNicReseller\Provider as CentralNicResellerProvider;
use Upmind\ProvisionProviders\DomainNames\Data\AutoRenewParams;
use Upmind\ProvisionProviders\DomainNames\Data\ContactResult;
use Upmind\ProvisionProviders\DomainNames\Data\DacParams;
use Upmind\ProvisionProviders\DomainNames\Data\DacResult;
use Upmind\ProvisionProviders\DomainNames\Data\DomainResult;
use Upmind\ProvisionProviders\DomainNames\Data\EppCodeResult;
use Upmind\ProvisionProviders\DomainNames\Data\EppParams;
use Upmind\ProvisionProviders\DomainNames\Data\GlueRecordsResult;
use Upmind\ProvisionProviders\DomainNames\Data\IpsTagParams;
use Upmind\ProvisionProviders\DomainNames\Data\LockParams;
use Upmind\ProvisionProviders\DomainNames\Data\PollParams;
use Upmind\ProvisionProviders\DomainNames\Data\PollResult;
use Upmind\ProvisionProviders\DomainNames\Data\RegisterDomainParams;
use Upmind\ProvisionProviders\DomainNames\Data\RemoveGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\RenewParams;
use Upmind\ProvisionProviders\DomainNames\Data\ResendVerificationParams;
use Upmind\ProvisionProviders\DomainNames\Data\ResendVerificationResult;
use Upmind\ProvisionProviders\DomainNames\Data\SetGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\TransferParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\VerificationStatusParams;
use Upmind\ProvisionProviders\DomainNames\Data\VerificationStatusResult;
use Upmind\ProvisionProviders\DomainNames\Helper\Utils;
use Upmind\ProvisionProviders\DomainNames\Moniker\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\Moniker\Helper\MonikerApi;

/**
 * Moniker provider.
 *
 * Moniker uses the same CentralNic SDK as CentralNic Reseller (registrar `MONIKER`), so it extends it.
 * Moniker has no EPP endpoint though, so every function which uses EPP in CentralNic Reseller is
 * overridden here to use the Moniker API instead.
 *
 * Inherited as-is (already API based): getInfo(), updateRegistrantContact(), updateNameservers(), getStatus().
 *
 * @property MonikerApi|null $api
 */
class Provider extends CentralNicResellerProvider
{
    public function __construct(Configuration $configuration)
    {
        parent::__construct($configuration);
    }

    public static function aboutProvider(): AboutData
    {
        return AboutData::create()
            ->setName('Moniker')
            ->setDescription(
                'Moniker, Built For Domain Investors. '
                . 'Buy, sell, manage, and monetize domain names.'
            )
            ->setLogoUrl('https://api.upmind.io/images/logos/provision/moniker-logo.svg');
    }

    /**
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function poll(PollParams $params): PollResult
    {
        $this->errorResult('Operation not supported');
    }

    /**
     * @throws \Exception
     */
    public function domainAvailabilityCheck(DacParams $params): DacResult
    {
        $tlds = $this->filterCheckableTlds($params->tlds);

        if (empty($tlds)) {
            return DacResult::create(['domains' => []]);
        }

        $domains = array_map(static fn ($tld) => Utils::getDomain($params->sld, $tld), $tlds);

        return DacResult::create([
            'domains' => $this->api()->checkMultipleDomains($domains),
        ]);
    }

    /**
     * @throws \Exception
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function register(RegisterDomainParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        $checkResult = $this->api()->checkMultipleDomains([$domainName]);

        if (!$checkResult[0]->can_register) {
            $this->errorResult('This domain is not available to register', ['check' => $checkResult[0]]);
        }

        try {
            $this->api()->register(
                $domainName,
                intval($params->renew_years),
                $params->nameservers->pluckHosts(),
                $params->registrant,
                $params->admin,
                $params->tech,
                $params->billing
            );

            return $this->_getInfo($domainName, sprintf('Domain %s was registered successfully!', $domainName));
        } catch (ProvisionFunctionError $e) {
            $this->errorResult(
                sprintf('Domain %s registration error: %s', $domainName, $e->getMessage()),
                $e->getData(),
                array_merge($e->getDebug(), $params->toArray()),
                $e
            );
        }
    }

    /**
     * Moniker does not support renewing on transfer, so renew_years is not used; renew once the transfer completes.
     *
     * @throws \Exception
     * @throws \Propaganistas\LaravelPhone\Exceptions\NumberParseException
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function transfer(TransferParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            return $this->_getInfo($domainName, 'Domain active in registrar account');
        } catch (ProvisionFunctionError $e) {
            if (!$this->errorIsDomainNotFound($e)) {
                throw $e;
            }

            // domain not in account - initiate transfer below
        }

        try {
            $result = $this->api()->initiateTransfer(
                $domainName,
                intval($params->renew_years),
                $params->epp_code ?: null,
                $params->registrant ?? null,
                $params->admin ?? null,
                $params->tech ?? null,
                $params->billing ?? null
            );
        } catch (ProvisionFunctionError $e) {
            $this->errorResult(
                sprintf('Domain %s transfer error: %s', $domainName, $e->getMessage()),
                $e->getData(),
                $e->getDebug(),
                $e
            );
        }

        $this->errorResult(sprintf('Transfer for %s domain successfully initiated!', $domainName), [
            'transfer_id' => $result['transactid'] ?? null,
            'transfer_status' => $result['status'] ?? null,
        ]);
    }

    /**
     * @throws \Exception
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function renew(RenewParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        try {
            $this->api()->renew($domainName, intval($params->renew_years));

            return $this->_getInfo($domainName, sprintf('Renewal for %s domain was successful!', $domainName));
        } catch (ProvisionFunctionError $e) {
            $this->errorResult(
                sprintf('Domain %s renewal error: %s', $domainName, $e->getMessage()),
                $e->getData(),
                array_merge($e->getDebug(), $params->toArray()),
                $e
            );
        }
    }

    /**
     * @throws \Exception
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function _getInfo(string $domain, $msg = 'Domain data obtained'): DomainResult
    {
        return DomainResult::create($this->api()->getDomainInfo($domain), false)->setMessage($msg);
    }

    /**
     * @throws \Exception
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

        $contact = $this->api()->updateContact(
            Utils::getDomain($params->sld, $params->tld),
            $params->contact,
            $contactType
        );

        return ContactResult::create($contact);
    }

    /**
     * @throws \Exception
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function setLock(LockParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);
        $lock = (bool) $params->lock;

        if ($this->api()->getRegistrarLockStatus($domainName) === $lock) {
            return $this->_getInfo(
                $domainName,
                sprintf('Domain %s already %s', $domainName, $lock ? 'locked' : 'unlocked')
            );
        }

        $this->api()->setRegistrarLock($domainName, $lock);

        return $this->_getInfo($domainName, sprintf('Lock %s!', $lock ? 'enabled' : 'disabled'));
    }

    /**
     * @throws \Exception
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function setAutoRenew(AutoRenewParams $params): DomainResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        $this->api()->setRenewalMode($domainName, (bool) $params->auto_renew);

        return $this->_getInfo($domainName, 'Auto-renew mode updated');
    }

    /**
     * @throws \Exception
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getEppCode(EppParams $params): EppCodeResult
    {
        $eppCode = $this->api()->getDomainEppCode(Utils::getDomain($params->sld, $params->tld));

        if (!$eppCode) {
            $this->errorResult('Unable to obtain EPP code for this domain!');
        }

        return EppCodeResult::create([
            'epp_code' => $eppCode,
        ])->setMessage('EPP/Auth code obtained');
    }

    /**
     * Change the IPS tag of a .uk domain. This transfers the domain away to the registrar with the given tag.
     *
     * @throws \Exception
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function updateIpsTag(IpsTagParams $params): ResultData
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);

        if (Utils::getRootTld($params->tld) !== 'uk') {
            $this->errorResult('IPS tag can only be changed for .uk domains');
        }

        $this->api()->changeTagDotUk($domainName, (string) $params->ips_tag);

        return $this->okResult(sprintf('IPS tag for domain %s has been changed!', $domainName));
    }

    /**
     * @throws \Exception
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function getVerificationStatus(VerificationStatusParams $params): VerificationStatusResult
    {
        $result = $this->api()->getRegistrantVerification(Utils::getDomain($params->sld, $params->tld));

        $status = strtolower((string) ($result['currentstatus'] ?? '')) ?: 'unknown';
        $deadline = !empty($result['expirationdate']) ? Utils::formatDate($result['expirationdate']) : null;

        return VerificationStatusResult::create([
            'icann_verification_status' => $status,
            'verification_deadline' => $deadline,
            'provider_specific_data' => array_diff_key($result, array_flip(['transactid', 'status'])),
        ]);
    }

    /**
     * @throws \Exception
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function resendVerificationEmail(ResendVerificationParams $params): ResendVerificationResult
    {
        $this->api()->sendRegistrantVerification(Utils::getDomain($params->sld, $params->tld));

        return ResendVerificationResult::create([
            'success' => true,
            'message' => 'Verification email sent successfully',
        ]);
    }

    /**
     * @throws \Exception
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

        $this->api()->setGlueRecord($domainName, $hostname, $ips);

        return GlueRecordsResult::create()
            ->setGlueRecords($this->api()->listGlueRecords($domainName))
            ->setMessage(sprintf('Glue record %s set', $hostname));
    }

    /**
     * @throws \Exception
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    public function removeGlueRecord(RemoveGlueRecordParams $params): GlueRecordsResult
    {
        $domainName = Utils::getDomain($params->sld, $params->tld);
        $hostname = $this->getGlueRecordHostname($params->hostname, $domainName);

        $this->api()->removeGlueRecord($hostname);

        return GlueRecordsResult::create()
            ->setGlueRecords($this->api()->listGlueRecords($domainName))
            ->setMessage(sprintf('Glue record %s removed', $hostname));
    }

    /**
     * Moniker reports domains which are not in the account as "permission is not granted".
     */
    protected function errorIsDomainNotFound(Throwable $e): bool
    {
        return Str::contains(mb_strtolower($e->getMessage()), ['permission is not granted', 'does not exist']);
    }

    /**
     * Moniker has no EPP endpoint; fail instead of connecting to CentralNic Reseller's EPP server.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    protected function connect(): EppConnection
    {
        $this->errorResult('EPP is not supported by Moniker');
    }

    /**
     * @throws \Exception
     */
    protected function api(): MonikerApi
    {
        if (isset($this->api)) {
            return $this->api;
        }

        $this->api = new MonikerApi($this->configuration, $this->getLogger(), 'MONIKER');

        return $this->api;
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

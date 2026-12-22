<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames;

use GuzzleHttp\HandlerStack;
use GuzzleHttp\MessageFormatter;
use GuzzleHttp\Middleware;
use Psr\Http\Message\MessageInterface;
use Psr\Log\LogLevel;
use Upmind\ProvisionBase\Provider\BaseCategory;
use Upmind\ProvisionBase\Provider\Contract\LogsDebugData;
use Upmind\ProvisionBase\Provider\DataSet\AboutData;
use Upmind\ProvisionBase\Provider\DataSet\ResultData;
use Upmind\ProvisionProviders\DomainNames\Data\ContactResult;
use Upmind\ProvisionProviders\DomainNames\Data\DacParams;
use Upmind\ProvisionProviders\DomainNames\Data\DacResult;
use Upmind\ProvisionProviders\DomainNames\Data\DomainInfoParams;
use Upmind\ProvisionProviders\DomainNames\Data\DomainResult;
use Upmind\ProvisionProviders\DomainNames\Data\DisableDnssecParams;
use Upmind\ProvisionProviders\DomainNames\Data\EnableDnssecParams;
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
use Upmind\ProvisionProviders\DomainNames\Data\TransferParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateDomainContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\UpdateNameserversParams;
use Upmind\ProvisionProviders\DomainNames\Data\VerificationStatusParams;
use Upmind\ProvisionProviders\DomainNames\Data\VerificationStatusResult;
use Upmind\ProvisionProviders\DomainNames\Data\ResendVerificationParams;
use Upmind\ProvisionProviders\DomainNames\Data\ResendVerificationResult;
use Upmind\ProvisionProviders\DomainNames\Data\SetGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\RemoveGlueRecordParams;
use Upmind\ProvisionProviders\DomainNames\Data\GlueRecordsResult;
use Upmind\ProvisionProviders\DomainNames\Data\StatusResult;
use Upmind\ProvisionProviders\DomainNames\Helper\RedactingLogger;

abstract class Category extends BaseCategory
{
    public static function aboutCategory(): AboutData
    {
        return AboutData::create()
            ->setName('Domain Names')
            ->setDescription('Register, transfer, renew and manage domain names through various registries and registrar/reseller platforms')
            ->setIcon('world');
    }

    /**
     * Poll for the latest relevant domain event notifications e.g., successful transfer-in, domain deletion etc.
     */
    abstract public function poll(PollParams $params): PollResult;

    /**
     * Check the availability of a domain SLD across one or more TLDs.
     */
    abstract public function domainAvailabilityCheck(DacParams $params): DacResult;

    /**
     * Register a new domain name.
     */
    abstract public function register(RegisterDomainParams $params): DomainResult;

    /**
     * Initiate and/or check a domain name transfer, returning successfully if transfer is complete.
     */
    abstract public function transfer(TransferParams $params): DomainResult;

    /**
     * Renew a domain name for a given number of years.
     */
    abstract public function renew(RenewParams $params): DomainResult;

    /**
     * Get information about a domain name including status, expiry date, nameservers, contacts etc.
     */
    abstract public function getInfo(DomainInfoParams $params): DomainResult;

    /**
     * Create or update a domain's DNSSEC Delegation Signer record.
     */
    abstract public function enableDnssec(EnableDnssecParams $params): DomainResult;

    /**
     * Remove a domain's DNSSEC Delegation Signer record.
     */
    abstract public function disableDnssec(DisableDnssecParams $params): DomainResult;

    /**
     * Update the registrant contact details of a domain name.
     *
     * @deprecated
     */
    abstract public function updateRegistrantContact(UpdateDomainContactParams $params): ContactResult;

    /**
     * Update any of the available contact details of a domain name.
     */
    abstract public function updateContact(UpdateContactParams $params): ContactResult;

    /**
     * Update a domain's nameservers
     */
    abstract public function updateNameservers(UpdateNameserversParams $params): NameserversResult;

    /**
     * Lock or unlock a domain name for transfers and changes.
     */
    abstract public function setLock(LockParams $params): DomainResult;

    /**
     * Toggle registry auto-renewal for a domain name.
     */
    abstract public function setAutoRenew(AutoRenewParams $params): DomainResult;

    /**
     * Get the EPP/Auth code of a domain name.
     */
    abstract public function getEppCode(EppParams $params): EppCodeResult;

    /**
     * Release a domain name to a new IPS tag (UK-only).
     */
    abstract public function updateIpsTag(IpsTagParams $params): ResultData;

    /**
     * Get domain verification status (ICANN, AU eligibility, etc.)
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    abstract public function getVerificationStatus(VerificationStatusParams $params): VerificationStatusResult;

    /**
     * Resend domain verification email to registrant.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    abstract public function resendVerificationEmail(ResendVerificationParams $params): ResendVerificationResult;

    /**
     * Set a glue record for a domain.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    abstract public function setGlueRecord(SetGlueRecordParams $params): GlueRecordsResult;

    /**
     * Remove a glue record from a domain.
     *
     * @throws \Upmind\ProvisionBase\Exception\ProvisionFunctionError
     */
    abstract public function removeGlueRecord(RemoveGlueRecordParams $params): GlueRecordsResult;

    /**
     * Get the current status of a domain name.
     *
     * Returns a normalized status (active, expired, transferred_away, cancelled, unknown, not_implemented)
     * along with the expiry date and raw provider statuses.
     */
    abstract public function getStatus(DomainInfoParams $params): StatusResult;

    /**
     * Same stack as the base, but logs through a logger that masks credentials.
     */
    protected function getGuzzleHandlerStack(bool $debugLog = false): HandlerStack
    {
        $stack = HandlerStack::create();
        $stack->push(Middleware::history($this->guzzleHistory));

        if (!$debugLog || !$this instanceof LogsDebugData) {
            return $stack;
        }

        $rewindMessageBody = function (MessageInterface $message) {
            $message->getBody()->rewind();
            return $message;
        };

        $stack->push(Middleware::mapRequest($rewindMessageBody), 'Rewind-Request-Stream-After-Logging');
        $stack->push(Middleware::mapResponse($rewindMessageBody), 'Rewind-Response-Stream-After-Logging');
        $stack->push(
            Middleware::log(
                new RedactingLogger($this->getLogger()),
                new MessageFormatter(MessageFormatter::DEBUG . PHP_EOL),
                LogLevel::DEBUG
            ),
            'Logger'
        );

        return $stack;
    }
}

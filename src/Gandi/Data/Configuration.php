<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Gandi\Data;

use Upmind\ProvisionBase\Provider\DataSet\DataSet;
use Upmind\ProvisionBase\Provider\DataSet\Rules;

/**
 * Gandi configuration.
 *
 * Billing rules for register/transfer (enforced by Gandi):
 * - Without sharing_id the account's user organisation pays, and the domain owner must have the same
 *   first and last name as the account holder.
 * - With a sharing_id (non-reseller) that organisation pays, and the domain owner must have the same
 *   organisation name as that organisation.
 * - With reseller enabled, sharing_id must be the reseller organisation's ID; any customer can then be
 *   the domain owner. This is the only mode that supports registering/transferring domains for customers.
 *
 * @link https://api.gandi.net/docs/domains/#post-v5-domain-domains
 *
 * @property-read string $api_token API token
 * @property-read bool|null $sandbox Make API requests against the sandbox environment
 * @property-read string|null $sharing_id Organization/reseller billing ID
 * @property-read bool|null $reseller Is the configuration for a reseller
 */
class Configuration extends DataSet
{
    public static function rules(): Rules
    {
        return new Rules([
            'api_token' => ['required', 'string', 'min:6'],
            'sandbox' => ['nullable', 'boolean'],
            'sharing_id' => ['nullable', 'string'],
            'reseller' => ['nullable', 'boolean']
        ]);
    }

    public function isSandbox(): bool
    {
        return (bool) $this->sandbox;
    }

    public function isReseller(): bool
    {
        return (bool) $this->reseller;
    }
}

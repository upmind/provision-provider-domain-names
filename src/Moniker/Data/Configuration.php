<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Moniker\Data;

use Upmind\ProvisionBase\Provider\DataSet\Rules;
use Upmind\ProvisionProviders\DomainNames\InternetBS\Data\Configuration as InternetBSConfiguration;

/**
 * Moniker configuration.
 *
 * The configuration keys are kept as they were for backwards compatibility with existing Moniker
 * configurations (and the Hexonet "migrated to Moniker" proxy), so the API key is stored in `username`
 * rather than InternetBS's `api_key`.
 *
 * @property-read string $username Moniker API key
 * @property-read string $password Moniker API password
 * @property-read bool|null $sandbox Make API requests against the sandbox environment
 * @property-read bool|null $debug Whether or not to enable debug logging
 */
class Configuration extends InternetBSConfiguration
{
    public static function rules(): Rules
    {
        return new Rules([
            'username' => ['required', 'string', 'min:3'],
            'password' => ['required', 'string', 'min:6'],
            'sandbox' => ['nullable', 'boolean'],
            'debug' => ['nullable', 'boolean'],
        ]);
    }

    /**
     * The API key is stored in `username`, for backwards compatibility.
     */
    public function getApiKey(): string
    {
        return $this->username;
    }
}

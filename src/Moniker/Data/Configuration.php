<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Moniker\Data;

use Upmind\ProvisionProviders\DomainNames\CentralNicReseller\Data\Configuration as CentralNicResellerConfiguration;

/**
 * Moniker configuration.
 *
 * Moniker authenticates with an API key and password. The API key is stored in the `username`
 * field to keep backwards compatibility with existing Moniker configurations (and the Hexonet
 * "migrated to Moniker" proxy), and is sent to the API as `apikey` by the CentralNic SDK.
 *
 * @property-read string $username Moniker API Key
 * @property-read string $password Moniker API password
 * @property-read bool|null $sandbox Make API requests against the sandbox (OTE) environment
 */
class Configuration extends CentralNicResellerConfiguration
{
}

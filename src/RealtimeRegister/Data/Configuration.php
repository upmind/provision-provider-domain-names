<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\RealtimeRegister\Data;

use Upmind\ProvisionBase\Provider\DataSet\DataSet;
use Upmind\ProvisionBase\Provider\DataSet\Rules;

/**
 * RealtimeRegister configuration.
 *
 * @property-read string $customer Customer
 * @property-read string $api_key API key
 * @property-read bool|null $sandbox Make API requests against the sandbox environment
 * @property-read string|null $brand Handle of an existing brand to link newly created contacts to (empty for the default brand)
 * @property-read bool|null $debug Whether or not to log API requests and responses
 */
class Configuration extends DataSet
{
    public static function rules(): Rules
    {
        return new Rules([
            'customer' => ['required', 'string'],
            'api_key' => ['required', 'string'],
            'sandbox' => ['nullable', 'boolean'],
            'brand' => ['nullable', 'string', 'min:3', 'max:40', 'regex:/^[a-zA-Z0-9\-_@.]+$/'],
            'debug' => ['nullable', 'boolean'],
        ]);
    }
}

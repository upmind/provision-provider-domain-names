<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\ArabyHost\Data;

use Upmind\ProvisionBase\Provider\DataSet\DataSet;
use Upmind\ProvisionBase\Provider\DataSet\Rules;

/**
 * ArabyHost configuration.
 *
 * @property-read string $api_key API key of the domain reseller account
 */
class Configuration extends DataSet
{
    public static function rules(): Rules
    {
        return new Rules([
            'api_key' => ['required', 'string', 'min:6'],
        ]);
    }
}

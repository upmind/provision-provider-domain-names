<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Moniker;

use Upmind\ProvisionBase\Provider\DataSet\AboutData;
use Upmind\ProvisionProviders\DomainNames\CentralNicReseller\Provider as CentralNicResellerProvider;
use Upmind\ProvisionProviders\DomainNames\Moniker\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\Moniker\Helper\MonikerApi;

/**
 * Moniker provider.
 *
 * Moniker is using the same API as CentralNic Reseller, so it extends it, but passing 'MONIKER' as the registrar.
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
}

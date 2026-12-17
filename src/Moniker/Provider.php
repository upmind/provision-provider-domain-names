<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Moniker;

use GuzzleHttp\Client;
use Upmind\ProvisionBase\Provider\DataSet\AboutData;
use Upmind\ProvisionProviders\DomainNames\InternetBS\Helper\InternetBSApi;
use Upmind\ProvisionProviders\DomainNames\InternetBS\Provider as InternetBSProvider;
use Upmind\ProvisionProviders\DomainNames\Moniker\Data\Configuration;
use Upmind\ProvisionProviders\DomainNames\Moniker\Helper\MonikerApi;

/**
 * Moniker provider.
 *
 * Moniker is using the same API platform as InternetBS Reseller, so it extends it.
 */
class Provider extends InternetBSProvider
{
    /**
     * @var MonikerApi|null The API instance for interacting with Moniker
     */
    protected $api;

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
            ->setLogoUrl('https://api.upmind.io/images/logos/provision/moniker-logo_2x.png');
    }

    protected function api(): MonikerApi
    {
        if (isset($this->api)) {
            return $this->api;
        }

        $client = new Client([
            'headers' => [
                'User-Agent' => 'Upmind/ProvisionProviders/DomainNames/MonikerApi',
            ],
            'connect_timeout' => 10,
            'timeout' => 60,
            'verify' => true,
            'handler' => $this->getGuzzleHandlerStack(boolval($this->configuration->debug)),
        ]);

        return $this->api = new MonikerApi($client, $this->configuration);
    }
}

<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\Helper;

use Upmind\ProvisionProviders\DomainNames\Helper\Countries;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;

/**
 * State lookups load data through upmind/pragmarx-countries.
 *
 * If the infinite getIterator() loop fixed in v0.9.2 returns, PHP crashes.
 * On PHP 8.3+ the test fails with "Maximum call stack size reached".
 * On PHP 8.1 and 8.2 PHP segfaults: PHPUnit exits with code 139 and no test summary.
 */
class CountriesTest extends TestCase
{
    public function test_state_name_to_code(): void
    {
        $this->assertSame('CA', Countries::stateNameToCode('US', 'California'));
    }

    public function test_state_code_to_name(): void
    {
        $this->assertSame('California', Countries::stateCodeToName('US', 'CA'));
    }

    public function test_unknown_state_name_returns_null(): void
    {
        $this->assertNull(Countries::stateNameToCode('US', 'Atlantis'));
    }
}

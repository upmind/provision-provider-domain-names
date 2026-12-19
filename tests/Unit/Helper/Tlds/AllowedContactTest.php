<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\Helper\Tlds;

use Upmind\ProvisionProviders\DomainNames\Data\ContactParams;
use Upmind\ProvisionProviders\DomainNames\Helper\Tlds\AllowedContact;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;

class AllowedContactTest extends TestCase
{
    private array $unsupportedTlds = [
        '.si',
    ];

    public function test_list_of_domains_do_not_support_organisation_contact(): void
    {
        foreach ($this->unsupportedTlds as $tld) {
            $this->assertFalse(
                AllowedContact::techAllowsOrganisation($tld),
                'Failed asserting that `' . $tld . '` does not support organisation contact.'
            );
        }
    }

    public function test_com_tld_supports_organisation_contact(): void
    {
        $this->assertTrue(AllowedContact::techAllowsOrganisation('.com'));
    }

    public function test_si_cctld_without_dot_does_not_support_organisation_contact(): void
    {
        $this->assertFalse(AllowedContact::techAllowsOrganisation('si'));
    }

    public function test_si_cctld_uppercase_does_not_support_organisation_contact(): void
    {
        $this->assertFalse(AllowedContact::techAllowsOrganisation('.SI'));
    }

    public function test_si_second_level_tld_does_not_support_organisation_contact(): void
    {
        $this->assertFalse(AllowedContact::techAllowsOrganisation('.com.si'));
    }

    public function test_tld_ending_in_si_supports_organisation_contact(): void
    {
        $this->assertTrue(AllowedContact::techAllowsOrganisation('.asi'));
    }

    public function test_normalise_tech_contact_removes_organisation_for_unsupported_tld(): void
    {
        $contact = $this->contact(['name' => 'Jane Smith', 'organisation' => 'Example Ltd']);

        $result = AllowedContact::normaliseTechContact($contact, '.si');

        $this->assertSame('Jane Smith', $result->name);
        $this->assertNull($result->organisation);
        $this->assertSame('tech@example.com', $result->email);
    }

    public function test_normalise_tech_contact_uses_organisation_as_name_when_name_is_empty(): void
    {
        $contact = $this->contact(['organisation' => 'Example Ltd']);

        $result = AllowedContact::normaliseTechContact($contact, '.si');

        $this->assertSame('Example Ltd', $result->name);
        $this->assertNull($result->organisation);
    }

    public function test_normalise_tech_contact_does_not_change_given_contact(): void
    {
        $contact = $this->contact(['name' => 'Jane Smith', 'organisation' => 'Example Ltd']);

        AllowedContact::normaliseTechContact($contact, '.si');

        $this->assertSame('Example Ltd', $contact->organisation);
    }

    public function test_normalise_tech_contact_returns_contact_without_organisation_unchanged(): void
    {
        $contact = $this->contact(['name' => 'Jane Smith']);

        $this->assertSame($contact, AllowedContact::normaliseTechContact($contact, '.si'));
    }

    public function test_normalise_tech_contact_returns_contact_unchanged_for_supported_tld(): void
    {
        $contact = $this->contact(['name' => 'Jane Smith', 'organisation' => 'Example Ltd']);

        $this->assertSame($contact, AllowedContact::normaliseTechContact($contact, '.com'));
    }

    private function contact(array $data): ContactParams
    {
        return ContactParams::create(array_merge([
            'email' => 'tech@example.com',
            'phone' => '+442071234567',
            'address1' => '1 Example Street',
            'city' => 'London',
            'postcode' => 'SW1A 1AA',
            'country_code' => 'GB',
        ], $data));
    }
}

<?php

declare(strict_types = 1);

namespace Upmind\ProvisionProviders\DomainNames\Helper\Tlds;

use Illuminate\Support\Arr;
use Upmind\ProvisionProviders\DomainNames\Data\ContactParams;
use Upmind\ProvisionProviders\DomainNames\Data\Enums\ContactType;
use Upmind\ProvisionProviders\DomainNames\Helper\Utils;

/**
 * Contact rules per TLD and contact type.
 */
class AllowedContact
{
    /**
     * TLDs that do not allow an organisation, keyed by contact type.
     *
     * @var array<string, string[]>
     */
    private static array $organisationNotAllowed = [
        ContactType::TECH => [
            'si',
        ],
    ];

    /**
     * Whether the TLD allows an organisation in the tech contact.
     */
    public static function techAllowsOrganisation(string $tld): bool
    {
        return self::allowsOrganisation(ContactType::TECH(), $tld);
    }

    /**
     * Return the tech contact without organisation if the TLD does not allow one.
     * An empty name takes the organisation value. The given contact does not change.
     */
    public static function normaliseTechContact(ContactParams $contact, string $tld): ContactParams
    {
        return self::normalise(ContactType::TECH(), $contact, $tld);
    }

    private static function allowsOrganisation(ContactType $contactType, string $tld): bool
    {
        $tlds = self::$organisationNotAllowed[$contactType->getValue()] ?? [];

        return !in_array(Utils::normalizeTld($tld), $tlds, true)
            && !in_array(Utils::getRootTld($tld), $tlds, true);
    }

    private static function normalise(ContactType $contactType, ContactParams $contact, string $tld): ContactParams
    {
        if (empty($contact->organisation) || self::allowsOrganisation($contactType, $tld)) {
            return $contact;
        }

        return ContactParams::create(array_merge(
            Arr::except($contact->toArray(), ['organisation']),
            ['name' => $contact->name ?: $contact->organisation],
        ));
    }
}

# Changelog

All notable changes to the package will be documented in this file.

## Unreleased

- Require PHP 8.4; support PHP 8.4 and 8.5.
- Require Laravel 13 (`illuminate/support` ^13.0).
- Require `guzzlehttp/guzzle` ^8.0 and `upmind/provision-provider-base` ^5.0.
- Require `propaganistas/laravel-phone` ^6.0 and a Laravel 13 compatible `upmind/pragmarx-countries` release.
- Update dev dependencies to `orchestra/testbench` ^11.0, `phpstan/phpstan` ^2.0 and `phpunit/phpunit` ^12.0 || ^13.0.
- Read Guzzle error responses from `ResponseException` only. Guzzle 8 removed `RequestException::getResponse()`.
- Catch Guzzle `NetworkException` instead of `ConnectException` in OpusDNS and Netistrar, so read timeouts keep the same handling.
- Send the InternetX `X-Domainrobot-Context` header as a string.
- Send the OpenSRS `Content-Length` header as a string. Guzzle 8 rejects a non-string header value.
- Use `PhoneNumber::toLibPhoneObject()` in LogicBoxes and OpenProvider. laravel-phone 6 removed `getPhoneNumberInstance()`.
- Remove the `getGuzzleHandlerStack()` argument in Hexonet. Base v5 removed it.
- Remove the `$autoValidation` argument from `DomainResult::__construct()`. Base v5 removed it from `DataSet`. Call `autoValidation(false)` on the instance.
- Declare nullable parameters explicitly (PHP 8.4 deprecation).

## [v2.35.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.35.0) - 2026-12-02

- Add OpusDNS `setGlueRecord()` and `removeGlueRecord()`
- Add NameSilo `domainAvailabilityCheck()`
- Fix OpusDNS `domainAvailabilityCheck()`
- Add optional Realtime Register `brand` configuration, linking newly created contacts to an existing brand
- Update OpenSRS provider to explicitly disable WHOIS privacy (`f_whois_privacy=0`) on domain register and transfer when `whois_privacy` is false or the TLD does not support it.

## [v2.34.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.34.1) - 2026-11-05

- Update OpusDNS provider to disable auto-renew (`renewal_mode: expire`) on domain register and transfer.

## [v2.34.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.34.0) - 2026-10-20

- Add DNSSEC DS record management with Synergy Wholesale support.
- Add `enableDnssec()` and `disableDnssec()` category functions; unsupported providers return "Operation not supported".
- Add nullable `dnssec` DS record data to `DomainResult`.

## [v2.33.6](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.33.6) - 2026-10-16

- Update Realtime Register provider to remove `organization` field from the technical contact in `.si` tld related operations.
- Fix Realtime Register provider to correctly use `period` parameter for `register` & `transfer` operations.

## [v2.33.5](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.33.5) - 2026-10-08

- Update Ascio provider `getInfo` to throw error if domain is deleted from account

## [v2.33.4](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.33.4) - 2026-09-22

- Fix DomainNameAPI provider, correctly set contact lastname set via params.

## [v2.33.3](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.33.3) - 2026-09-08

- Update OpenProvider base URL for sandbox/testing

## [v2.33.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.33.2) - 2026-08-20

- Increase Enom request timeout to 120 seconds to avoid slow renew() timeouts
- Filter out availability checks for .ke domains in CentralNicReseller to prevent misleading results

## [v2.33.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.33.1) - 2026-08-10

- Fix DomainNameAPI provider, assert Reseller ID is a valid UUID.

## [v2.33.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.33.0) - 2026-08-10

- Implement DomainNameAPI provider REST API
- DomainNameAPI provider auto-handles implementation based on Reseller ID format. UUID uses REST, all other use SOAP. 

## [v2.32.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.32.0) - 2026-07-28

- Implement Ascio provider
- Add optional `operation_status` to DomainResult to signal pending/async operations such as register()

## [v2.31.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.31.1) - 2026-07-21

- Fix NameSilo, correctly set `auto_renew` property of `DomainResult` as returned from provider.

## [v2.31.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.31.0) - 2026-07-21

- Update NameSilo to associate multiple contacts with a domain in a single API call during domain registration
- Update NameSilo Configuration, allow handling sandbox API calls
- Update NameSilo getInfo() to return the `whois_privacy` status of a domain correctly.
- Update CentralNic Reseller provider to use `paidUntil` as the expiry date.

## [v2.30.3](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.30.3) - 2026-05-11

- Send `state` in Enom create/update requests
- Detect and throw error for CoCCA domains which have been lost to a different registrar

## [v2.30.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.30.2) - 2026-05-06

- Decode HTML entities before parsing XML from Namesilo API responses

## [v2.30.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.30.1) - 2026-04-16

- Update Synergy Logo

## [v2.30.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.30.0) - 2026-04-09

- Add OpusDNS provider

## [v2.29.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.29.1) - 2026-03-17

- Update OpenSRS domainAvailabilityCheck() to pass max_wait_time 10 to avoid timeouts caused by slow tld/registries

## [v2.29.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.29.0) - 2026-03-16

- Add "domain not found" error discrimination during getStatus() fallback logic for:
  - SynergyWholesale
  - LogicBoxes
  - Nominet
- Add "not_implemented" status to StatusResult for providers without an implementation

## [v2.28.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.28.1) - 2026-03-09

- Fix Enom getStatus() availability check fallback logic / error handling

## [v2.28.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.28.0) - 2026-03-05

- Implement GoDaddy getStatus() function
- Implement CentralnicReseller getStatus() function

## [v2.27.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.27.0) - 2026-02-27

- Fix RealtimeRegister .uk transfer period error
- Fix OpenProvider getting `renewal_date` as expiration date if present when getting domain info
- Fix OpenProvider, sanitising city, state, and postal code fields to exclude special characters
- Implement SynergyWholesale getStatus() function
- Implement Nominet getStatus() function
- Fix CentralnicReseller DomainResult to always use the `renewal_date` as expiry date

## [v2.26.5](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.26.5) - 2026-02-10

- Implement LogicBoxes getStatus() function

## [v2.26.4](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.26.4) - 2026-02-04

- Update BDReseller provider URL & logo asset
- Increase timeout for OpenSRS & HRS Domain availability check request to 15 seconds

## [v2.26.3](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.26.3) - 2026-01-26

- Implement Enom getStatus() function

## [v2.26.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.26.2) - 2026-01-23

- Remove registration period check from BDReseller register() implementation

## [v2.26.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.26.1) - 2026-01-19

- Add `sandbox` configuration value to BDReseller provider for determining API URL

## [v2.26.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.26.0) - 2026-01-16

- Add `extra` to StatusResult
- Implement OpenSRS getStatus() function

## [v2.25.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.25.1) - 2026-01-16

- Fix errant whitespace in UpdateContactParams.contact_type `in:` rule

## [v2.25.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.25.0) - 2026-01-16

- Implement updateContact() function to update billing, tech and admin contacts

## [v2.24.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.24.0) - 2026-01-06

- Implement BDReseller provider

## [v2.23.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.23.0) - 2025-12-16

- Add getStatus() function

## [v2.22.4](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.22.4) - 2025-12-15

- OpenSRS domainAvailabilityCheck() bug fixes
  - Handle empty lookup/premium items array
  - Fix handling of lookup result premium domains
  - Append `reason` to description where available

## [v2.22.3](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.22.3) - 2025-12-05

- Reduce number of API requests required for OpenSRS and HRS domainAvailabilityCheck()

## [v2.22.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.22.2) - 2025-12-04

- Fix GoDaddyApi::getDomainInfo() type error due to null nameservers in response

## [v2.22.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.22.1) - 2025-12-03

- Fix Netistrar setGlueRecord() function where host already exists

## [v2.22.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.22.0) - 2025-12-03

- Implement Netistrar provider

## [v2.21.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.21.0) - 2025-12-02

- Add setGlueRecord() and removeGlueRecord() functions
  - Add OpenSRS implementations
  - Add SynergyWholesale implementations
- Fix OpenSRS XML escape type errors

## [v2.20.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.20.0) - 2025-11-07

- Add getVerificationStatus() and resendVerificationEmail() functions
  - Add OpenSRS implementations
  - Add SynergyWholesale implementations

## [v2.19.8](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.19.8) - 2025-11-06

- Improve handling of `XX` country code as returned from Centralnic Reseller, when country is unknown.

## [v2.19.7](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.19.7) - 2025-10-27

- Remove `authcode` parameter when transfering a `.lu` domain via Realtime Register, as not required.

## [v2.19.6](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.19.6) - 2025-10-23

- Remove `period` parameter when transfering a `.lu` domain via Realtime Register, as they are automatically renewed for 1 year.

## [v2.19.5](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.19.5) - 2025-09-22

- Add HRS configuration setting to skip SSL verification

## [v2.19.4](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.19.4) - 2025-09-11

- Fix OpenProvider _getDomain() undefined contact handle index errors

## [v2.19.3](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.19.3) - 2025-08-13

- Fix OpenSRS timeout handling and type errors in domainAvailabilityCheck()

## [v2.19.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.19.2) - 2025-07-25

- Fix Enom provider DateTimeImmutable instantiation

## [v2.19.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.19.1) - 2025-07-24

- Fix Moniker provider binding in Laravel service

## [v2.19.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.19.0) - 2025-07-24

- Fix CentralnicReseller expiry date returned in DomainResult
- Fix Enom renew() to restore domains in grace period
- Add Moniker provider
- Add migrated property to Hexonet Configuration; proxy requests to either CentralnicReseller or Moniker
- Add property to SynergyWholesale configuration to use registrant contact for all other contact types
- Update OpenSRS domainAvailabilityCheck()
  - Improve error handling so failed lookups on particular TLDs don't fail the entire result
  - Reduce timeout to 10s per request
- Improve OpenSRS error handling for empty responses

## [v2.18.15](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.15) - 2025-07-03

- Change how CoccaEpp provider returns the eppCode (previously returned hashed, documentation advise to manually reset it)
- Fix getInfo() for UGRegistry provider error, using existing nameservers
- Prevent keeping open connection for providers with SOAP Client implementation, ie SynergyWholesale & DomainNameApi

## [v2.18.14](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.14) - 2025-06-20

- Add `verify_peer` configuration option to CoccaEpp client (fixes KENIC connections)
- Fix free transfer period in OpenSRS provider

## [v2.18.13](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.13) - 2025-05-08

- Relax ContactResult validation rules to allow empty return fields

## [v2.18.12](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.12) - 2025-04-18

- Fix SynergyWholesale checkMultipleDomains premium flag

## [v2.18.11](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.11) - 2025-04-17

- Fix timeout type error in SynergyWholesale provider

## [v2.18.10](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.10) - 2025-04-17

- Tweak SynergyWholesale AdditionalFieldNormaliser for .edu.au
- Add 5 second connection timeout to SynergyWholesale SOAP service

## [v2.18.9](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.9) - 2025-04-15

- Fix SoapFault handling in SynergyWholesale

## [v2.18.8](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.8) - 2025-04-11

- Fix php version compatibility of status mapping in SynergyWholesale

## [v2.18.7](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.7) - 2025-04-11

- Fix SynergyWholesale support for domains with OK_PENDING_COR status

## [v2.18.6](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.6) - 2025-04-03

- Update DomainNameApi to fail gracefully when failing to connect

## [v2.18.5](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.5) - 2025-04-03

- Fix Netim contact name parsing

## [v2.18.4](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.4) - 2025-04-03

- Fix Namesilo transfer() error for completed domain transfers

## [v2.18.3](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.3) - 2025-04-03

- Replace pragmarx/countries with fork for php 8 + psr/simple-cache 3 compatibility

## [v2.18.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.2) - 2025-04-01

- Update SynergyWholesaleApi::parseContact() to handle missing values
- Update SynergyWholesaleApi add support for eligibility fields during register
- Fix DomainNameApi handling of domains without contacts

## [v2.18.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.1) - 2025-04-01

- Update SynergyWholesale provider configuration to optionally override default API hostname

## [v2.18.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.18.0) - 2025-02-19

- Implement Netim provider

## [v2.17.9](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.17.9) - 2025-01-21

- Fix LogicBoxes\Provider::_parseContactInfo() where company is missing

## [v2.17.8](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.17.8) - 2024-12-05

- Fix OpenSrs getInfo() when nameserver_list is missing
- Remove ClientDeleteProhibited from lock statuses in providers:
  - Hexonet
  - CoccaEpp

## [v2.17.7](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.17.7) - 2024-11-22

- Update OpenSRS domain availability check to gracefully handle 'Invalid domain syntax' errors"

## [v2.17.6](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.17.6) - 2024-11-21

- Implement OpenSRS/HRS domain availability check

## [v2.17.5](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.17.5) - 2024-10-08

- Update TPPWholesaleResponse to gracefully handle HTML responses
- Add `account_id` and `account_option` to TPPWholesale configuration for register() and transfer()

## [v2.17.4](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.17.4) - 2024-09-27

- Update DomainNameApi add specific error for when registrant contact is not set, and workaround
  for updateRegistrantContact() when other contact types are also missing

## [v2.17.3](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.17.3) - 2024-09-25

- Update OpenProvider error handling, return api response data in provision result data

## [v2.17.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.17.2) - 2024-09-24

- Fix DomainNameAPI type error in domainInfoToResult()

## [v2.17.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.17.1) - 2024-09-19

- Remove existing order check from TPPWholesale renew()
- Update APPWholesale register() to pass AccountOption EXTERNAL in API call

## [v2.17.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.17.0) - 2024-09-09

- Add `auto_renew` to DomainResult
- Fix LogicBoxes _renewDomain() undefined index error

## [v2.16.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.16.1) - 2024-09-03

- Fix LogicBoxes _getDomain() whois_privacy bool cast

## [v2.16.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.16.0) - 2024-09-02

- Add `whois_privacy` to Register/Transfer params and DomainResult data
- Implement whois_privacy for LogicBoxes, OpenProvider + OpenSRS

## [v2.15.3](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.15.3) - 2024-09-02

- Update TPPWholesaleApi::checkMultipleDomains()
  -  Ensure only one result per domain, with sensible prioritisation
  -  Return available if the only result is that an order already exists

## [v2.15.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.15.2) - 2024-08-29

- Update TppWholesale renew() to throw an error if a scheduled renewal order already exists

## [v2.15.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.15.1) - 2024-08-20

- Update OpenSRS provider with exception handling for connection errors
- Update OpenSRS getEppCode() to reset EPP code if none set
- Tweak TppWHolesale inactive domain order data error message

## [v2.15.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.15.0) - 2024-08-15

- Implement Synergy Wholesale provider

## [v2.14.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.14.1) - 2024-08-15

- Remove invalid length validation rules from TPP Wholesale configuration

## [v2.14.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.14.0) - 2024-08-13

- Add optional `additional_fields` to RegisterDomainParams
- Implement TPP Wholesale provider

## [v2.13.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.13.1) - 2024-08-06

- Update Enom/Provider::updateNameservers() to return the param's NS, to avoid race condition
  where Enom does not immediately return the new NS when a "Get Info" is then called

## [v2.13.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.13.0) - 2024-07-29

- Update library for PHP 8 + Base lib v4

## [v2.12.42](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.42) - 2025-06-20

- Add verify_peer configuration option to CoccaEpp client (fixes KENIC connections)
- Fix free transfer period in OpenSRS provider

## [v2.12.41](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.41) - 2025-05-08

- Relax ContactResult validation rules to allow empty return fields

## [v2.12.40](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.40) - 2025-04-18

- Fix SynergyWholesale checkMultipleDomains premium flag

## [v2.12.39](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.39) - 2025-04-17

- Fix timeout type error in SynergyWholesale provider

## [v2.12.38](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.38) - 2025-04-17

- Tweak SynergyWholesale AdditionalFieldNormaliser for .edu.au
- Add 5 second connection timeout to SynergyWholesale SOAP service

## [v2.12.37](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.37) - 2025-04-15

- Fix SoapFault handling in SynergyWholesale

## [v2.12.36](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.36) - 2025-04-11

- Fix php version compatibility of status mapping in SynergyWholesale

## [v2.12.35](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.35) - 2025-04-11

- Fix SynergyWholesale support for domains with OK_PENDING_COR status

## [v2.12.34](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.34) - 2025-04-03

- Update DomainNameApi to fail gracefully when failing to connect

## [v2.12.33](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.33) - 2025-04-03

- Fix Netim contact name parsing

### [v2.12.32](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.32) - 2025-04-01

- Fix Namesilo transfer() error for completed domain transfers

### [v2.12.31](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.31) - 2025-04-01

- Update SynergyWholesaleApi::parseContact() to handle missing values
- Update SynergyWholesaleApi add support for eligibility fields during register
- Fix DomainNameApi handling of domains without contacts

## [v2.12.30](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.30) - 2025-04-01

- Update SynergyWholesale provider configuration to optionally override default API hostname

## [v2.12.29](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.29) - 2025-03-27

- Replace hexonet/php-sdk dependency with upmind/hexonet-php-sdk

## [v2.12.28](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.28) - 2025-02-19

- Implement Netim provider

## [v2.12.27](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.27) - 2025-01-21

- Fix LogicBoxes\Provider::_parseContactInfo() where company is missing

## [v2.12.25](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.25) - 2024-12-05

- Fix OpenSrs getInfo() when nameserver_list is missing
- Remove ClientDeleteProhibited from lock statuses in providers:
  - Hexonet
  - CoccaEpp

## [v2.12.24](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.24) - 2024-11-22

- Update OpenSRS domain availability check to gracefully handle 'Invalid domain syntax' errors"

## [v2.12.23](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.23) - 2024-11-21

- Implement OpenSRS/HRS domain availability check

## [v2.12.22](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.22) - 2024-10-08

- Update TPPWholesaleResponse to gracefully handle HTML responses
- Add `account_id` and `account_option` to TPPWholesale configuration for register() and transfer()

## [v2.12.21](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.21) - 2024-09-27

- Update DomainNameApi add specific error for when registrant contact is not set, and workaround
  for updateRegistrantContact() when other contact types are also missing

## [v2.12.20](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.20) - 2024-09-25

- Update OpenProvider error handling, return api response data in provision result data

## [v2.12.19](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.19) - 2024-09-24

- Fix DomainNameAPI type error in domainInfoToResult()

## [v2.12.18](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.18) - 2024-09-19

- Remove existing order check from TPPWholesale renew()
- Update APPWholesale register() to pass AccountOption EXTERNAL in API call

## [v2.12.17](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.17) - 2024-09-09

- Add `auto_renew` to DomainResult
- Fix LogicBoxes _renewDomain() undefined index error

## [v2.12.16](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.16) - 2024-09-03

- Fix LogicBoxes _getDomain() whois_privacy bool cast

## [v2.12.15](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.15) - 2024-09-02

- Add `whois_privacy` to Register/Transfer params and DomainResult data
- Implement whois_privacy for LogicBoxes, OpenProvider + OpenSRS

## [v2.12.14](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.14) - 2024-09-02

- Update TPPWholesaleApi::checkMultipleDomains()
  -  Ensure only one result per domain, with sensible prioritisation
  -  Return available if the only result is that an order already exists

## [v2.12.13](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.13) - 2024-08-29

- Update TppWholesale renew() to throw an error if a scheduled renewal order already exists

## [v2.12.12](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.12) - 2024-08-20

- Update OpenSRS provider with exception handling for connection errors
- Update OpenSRS getEppCode() to reset EPP code if none set
- Tweak TppWHolesale inactive domain order data error message

## [v2.12.11](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.11) - 2024-08-15

- Implement Synergy Wholesale provider

## [v2.12.10](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.10) - 2024-08-15

- Remove invalid length validation rules from TPP Wholesale configuration

## [v2.12.9](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.9) - 2024-08-13

- Add optional `additional_fields` to RegisterDomainParams
- Implement TPP Wholesale provider

## [v2.12.8](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.8) - 2024-08-06

- Update Enom/Provider::updateNameservers() to return the param's NS, to avoid race condition
  where Enom does not immediately return the new NS when a "Get Info" is then called

## [v2.12.7](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.7) - 2024-07-24

- Update DomainNameApi/Provider::contactParamsToSoap() fix for invalid/empty values

## [v2.12.6](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.6) - 2024-07-24

- Fix Utils::internationalPhoneToEpp() and eppPhoneToInternational() to work with invalid numbers

## [v2.12.5](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.5) - 2024-07-11

- Update CentralNicReseller/Helper/EppHelper::getContactInfo() to return null if object not found

## [v2.12.4](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.4) - 2024-07-02

- Fix EuroDNS unparenthesized ternary operation error

## [v2.12.3](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.3) - 2024-06-24

- Update EuroDNSApi::getDomainInfo(), ensure id is never empty

## [v2.12.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.2) - 2024-06-24

- Update EuroDNS fix null organisation parameter

## [v2.12.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.1) - 2024-05-31

- Update metaregistrar/php-epp-client dependency to ^1.0.12 to fix EPP extension issue with EurId

## [v2.12.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.12.0) - 2024-05-16

- Implement EurId provider

## [v2.11.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.11.0) - 2024-05-03

- Implement InternetX provider

## [v2.10.5](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.10.5) - 2024-04-15

- Update EnomApi::parseContact() map country code FX to FR

## [v2.10.4](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.10.4) - 2024-04-11

- Revert "OpenSRS providers to only set organisation on contacts when necessary" [v2.10.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.10.2)

## [v2.10.3](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.10.3) - 2024-04-08

- Fix ConnectReseller empty nameserver host DomainResult error

## [v2.10.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.10.2) - 2024-04-05

- Update ConnectReseller and OpenSRS providers to only set organisation on contacts when necessary

## [v2.10.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.10.1) - 2024-04-05

- Update CoccaEPP createContact() and updateContact() to only set organisation when necessary

## [v2.10.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.10.0) - 2024-04-04

- Add EuroDNS provider

## [v2.9.8](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.9.8) - 2024-03-15

- Add `disable_whois_privacy` to OpenProvider configuration to disable WHOIS privacy
  for new registrations

## [v2.9.7](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.9.7) - 2024-03-06

- Fix Enom transfer() issues with 'stuck' orders
  - Exclude transfer orders belonging to other registrars
  - Make additional call to get order data and check transferorderdetail status

## [v2.9.6](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.9.6) - 2024-02-16

- Update CentralNic getInfo() and transfer() to not return successful if domain belongs to another registrar

## [v2.9.5](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.9.5) - 2024-02-16

- Update OpenSRS transfer() to pass contact name as org_name if organisation is empty

## [v2.9.4](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.9.4) - 2024-01-16

- Update Register + Transfer params sld validation rules to forbid underscores

## [v2.9.3](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.9.3) - 2024-01-05

- Add .cloud to list of TLDs which don't support WHOIS privacy

## [v2.9.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.9.2) - 2023-12-22

- Update OpenProvider OTE/sandbox API URL

## [v2.9.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.9.1) - 2023-12-11

- Add LogicBoxes debug logging flag
- Update LogicBoxes API error handling
  - Catch 403 cloudflare responses
  - Throw errors for failed actions which don't have status 'error'

## [v2.9.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.9.0) - 2023-12-05

- Add HRS provider

## [v2.8.14](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.14) - 2023-10-25

- Update CoccaEpp\\Client handle unknown connection errors with a better error message

## [v2.8.13](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.13) - 2023-10-19

- Add more root TLDs to the unsupported list for WHOIS privacy

## [v2.8.12](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.12) - 2023-10-17

- Update RealtimeRegister transfer() to check if domain is active immediately after initiating transfer,
  necessary for TLDs that can transfer instantly

## [v2.8.11](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.11) - 2023-10-02

- Fix RealtimeRegister transfer() for .nu

## [v2.8.10](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.10) - 2023-09-29

- Update RealtimeRegister transfer()
  - Fix .nl transfers (omit period)
  - Default to admin contact for tech/billing, if missing

## [v2.8.9](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.9) - 2023-09-22

- Fix ConnectReseller _timestampToDateTime()

## [v2.8.8](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.8) - 2023-09-11

- Update LogicBoxes error message formatting; fix truncation issue where input string contains a period
- Update LogicBoxes API error results to include response in result data

## [v2.8.7](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.7) - 2023-08-29

- Fix DacParams sld validation

## [v2.8.6](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.6) - 2023-08-23

- Remove min length rules from RealtimeRegister configuration

## [v2.8.5](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.5) - 2023-08-01

- Fix OpenSRS debug/sandbox requests
- Improve OpenSRS improve auth error message
- Fix OpenSRS GetInfo where contact values are missing
- Fix OpenSRS empty string IPs returned for nameservers

## [v2.8.4](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.4) - 2023-07-17

- Update NameSilo register() to use Utils::tldSupportsWhoisPrivacy()

## [v2.8.3](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.3) - 2023-07-17

- Add .at to list of TLDs which don't support WHOIS privacy

## [v2.8.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.2) - 2023-07-12

- Loosen ContactResult validation; allow null `country_code`
- Fix DomainNameApi updateRegistrantContact() when admin/tech/billing contacts are already invalid

## [v2.8.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.1) - 2023-07-12

- Update Countries::nameToCode() to match localised + English country names
- Update DomainNameApi contactInfoToResult() to transform country name to code
- Fix duplicate statuses in DomainNameApi domainInfoToResult()

## [v2.8.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.8.0) - 2023-07-11

- Implement InternetBS provider

## [v2.7.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.7.1) - 2023-07-04

- Fix RealtimeRegister provider identifier
- Disable RealtimeRegister `poll()`
- Add RealtimeRegister logo, update description

## [v2.7.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.7.0) - 2023-07-03

- Implement RealtimeRegister provider

## [v2.6.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.6.0) - 2023-06-16

- Implement CentralNic reseller provider
- Relax ContactResult validation rules

## [v2.5.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.5.1) - 2023-06-14

- Add `Utils::tldSupportsLocking()`, disable lock for .io and .de
- Update Namecheap to use new Util method

## [v2.5.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.5.0) - 2023-06-12

- Implement GoDaddy provider
- Simplify obtaining name server hosts from params

## [v2.4.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.4.0) - 2023-06-01

- Implement CentralNic registry provider

## [v2.3.5](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.3.5) - 2023-06-01

- Fix OpenProvider transfer() fallback to default nameservers when NS lookup returns empty

## [v2.3.4](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.3.4) - 2023-05-31

- Update Namecheap contact phone processing to only convert to EPP format when
  required, to avoid errors for existing domains with invalid contact phone numbers
- Update Namecheap API error message formatting
- Update Namecheap renew() function, use reactivate method for expired domains
- Run code formatter

## [v2.3.3](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.3.3) - 2023-05-24

- Fix Enom transfer() logic to only return success upon transfer completion

## [v2.3.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.3.2) - 2023-05-12

- Fix transfer() contact handling where null is given

## [v2.3.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.3.1) - 2023-05-12

- Update Hexonet updateRegistrantContact() to always create a new contact object
  instead of updating existing handle

## [v2.3.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.3.0) - 2023-05-12

- Add nullable registrant, billing and tech contacts to TransferParams
- Make admin contact nullable in TransferParams
- Update ConnectReseller, Hexonet, LogicBoxes, NameSilo, OpenProvider and OpenSRS
  to use registrant contact data for transfers where available

## [v2.2.3](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.2.3) - 2023-05-10

- Normalize OpenProvider .es state name during contact create/update

## [v2.2.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.2.2) - 2023-04-28

- Fix OpenProvider _getDomain() undefined index errors

## [v2.2.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.2.1) - 2023-04-07

- Add .pt to list of TLDs which don't support WHOIS privacy

## [v2.2.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.2.0) - 2023-04-05

- Require `upmind/provision-provider-base` ^3.7
- Implement Namecheap provider

## [v2.1.0](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.1.0) - 2023-03-15

- Add Example provider as a basic template for creating new providers
- Add more builder methods to result data classes
- Add stateless Demo provider which returns fake data

## [v2.0.2](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.0.2) - 2023-03-06

- Update ConnectReseller _createContact() always pass a CompanyName in
  AddRegistrantContact API call

## [v2.0.1](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.0.1) - 2023-02-21

- Update Nominet EPP connect error handling
- Add missing provider logos

## [v2.0 -](https://github.com/upmind-automation/provision-provider-domain-names/releases/tag/v2.0) 2023-02-17

Initial public release

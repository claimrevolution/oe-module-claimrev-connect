# Payer-specific NPI for eligibility checks

**Status:** design agreed 2026-12-09. Ships in 2.3.0 (`release/2.3.0`).

## Problem

The NPI sent on an eligibility request is one global choice
(`EligibilityObjectCreator::buildRevenueToolsRequest`). It is the facility NPI, or the patient's
provider NPI when "Use Facility for Eligibility" is off. A customer whose Aetna checks need a different
NPI had no way to send it, so those checks failed.

## Decisions

| Question | Decision |
|---|---|
| Scope of a rule | **Per payer** (insurance company). Not per payer + facility. |
| What a rule says | `provider` NPI, `facility` NPI, or a `custom` NPI entered by the user. |
| Which checks | **Every** eligibility check for that payer: appointment, sweep, card, real-time. |
| Which products | **Eligibility only.** Coverage Discovery, Demographics and MBI Finder requests keep the default NPI even when the subscriber's payer has a rule. |
| Claims | **Untouched.** Eligibility only. |
| Where it's managed | A **Payer NPI Overrides** card on the module's Setup page. |
| Core changes | None. |

## Data

New table `mod_claimrev_eligibility_npi` (in `table.sql`, `#IfNotTable`):

| Column | Purpose |
|---|---|
| `id` | PK |
| `insurance_company_id` | Unique key. `insurance_companies.id`. |
| `npi_source` | `provider`, `facility` or `custom` |
| `npi` | The custom NPI (blank unless `custom`) |
| `updated_by`, `updated_at` | Audit |

## At check time

`EligibilityData::getSubscriberData` also returns `i.provider AS insurance_company_id`. In
`EligibilityObjectCreator`, for each subscriber row, a pure resolver picks the NPI:

`EligibilityNpiResolver::resolve(?array $rule, string $providerNpi, string $facilityNpi, bool $useFacilityDefault): string`

1. **No rule:** today's behaviour: the facility NPI when "Use Facility for Eligibility" is on,
   otherwise the provider NPI.
2. **`provider` / `facility`:** that NPI. If it is blank, fall back to the other one.
3. **`custom`:** the stored NPI if it is a valid NPI. Otherwise log the problem and use the no-rule
   default, so one typo never blocks every check for that payer.

A valid NPI is 10 digits and passes the Luhn check with the `80840` prefix (the CMS NPI check-digit
rule).

The request built without a subscriber row (patient demographics only) has no payer and keeps the
default.

The payer id is only fed into the NPI choice when the request includes the Eligibility product
(`EligibilityObjectCreator::buildObject`'s `$hasEligibility`); a Coverage Discovery, Demographics or
MBI Finder request builds the subscriber data as usual but never looks up a rule, so it keeps the
default NPI even for a payer that has one.

Rules are loaded per request with one query by `insurance_company_id`. A failure to read the table
(for example before the SQL upgrade runs) is caught and logged, and the default is used.

A rule saved or deleted after a check has been queued never changes that check: the NPI is resolved
once, when the request is built, and stored on the queued request — not re-resolved at send time.

## Setup page

A **Payer NPI Overrides** card on `public/setup.php`:

- A table of rules: payer name, source, NPI, and a Delete button.
- An **Add or update** form: a payer dropdown (active `insurance_companies`, by name), a source
  dropdown, and an NPI field required only for Custom. Saving a payer that already has a rule
  replaces it.
- The server validates the NPI (format + Luhn) and refuses an invalid custom NPI with a message.
- `acct/bill` ACL and CSRF, like the existing Setup actions. This is in addition to the Setup page's
  own `admin/manage_modules` check: reaching the page at all needs module-admin access, and saving or
  deleting a rule needs `acct/bill` on top of that. A user with module-admin access but no `acct/bill`
  sees the rules table read-only (no Delete buttons, no add form).

## Testing

- Unit: the resolver for every rule case and fallback; the NPI validator (valid, wrong length,
  non-digits, bad check digit); the repository SQL.
- Live: with an Aetna rule set to a custom NPI, an Aetna check sends that NPI (visible in the
  eligibility request JSON stored in `mod_claimrev_eligibility.request_json`), and another payer's
  check still sends the default.

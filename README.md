# Clinical Safety Sentinel

An OpenEMR module that watches clinically relevant configuration, code
and terminology. Changes go into a review queue with a hazard log, a review
workflow, readiness checks and signed reports. Two assurance modes decide what a
change means:

- **UK & EU**: evidence for **DCB0129** and **DCB0160**, reviewed by your
  Clinical Safety Officer (CSO), plus DTAC and EU EHDS readiness.
- **US ONC**: change control for the **45 CFR 170.315** certified criteria
  (OpenEMR 8.1.0, CHPL listing 11757). It adds the affected criteria,
  certification impact, re-tests, (g)(3) safety-enhanced design review,
  (b)(11) decision support attributes, certified-build drift, Real World Testing
  and the SAFER Guides.

Turn on either mode or both in Settings.

Sentinel provides evidence for the people accountable. It does not decide
whether a change is safe or still conformant. It does not by itself make an
organisation compliant with DCB0129, DCB0160 or the ONC Health IT Certification
Program. CHPL is authoritative for the certified criteria.

Status: **0.2.0, phases 1–3** (the base engine, the UK & EU mode and the US ONC
mode).

## What it watches

Every scan reads each watched source and stores a fingerprint of every item.
It compares the result with the previous scan.

| Source | Scope | Example |
|---|---|---|
| Code files | `files` | `src/`, `library/`, `interface/`, `templates/`, `sql/`, `portal/`, `ccdaservice/` … (other modules excluded) |
| Pick lists | `list:<id>` | `drug_route`, `drug_units`, `reaction`, `severity_ccda` |
| Global settings | `global` | `enable_allergy_check`, `enable_cdr`, `units_of_measurement` |
| Layouts | `layout:<form>` | `DEM` |
| Clinical decision rules | `clinical_rules` | flags, targets, actions |
| Terminology | `terminology` | revisions in `standardized_tables_track` |
| SMART apps | `smart_client` | enabled flag, scopes, grant types, DSI type (never secrets or keys) |
| DSI source attributes | `dsi_attribute` | `dsi_source_attributes` of external and predictive DSI apps |

When a scope is scanned for the first time, Sentinel only records its state.
Installing the module, or approving a pack that watches a new list, therefore
does not flood the queue.

Every change is recorded. A **finding** is raised only when a change matches a
rule in an **approved** rule pack.

## Rule packs

Rule packs are YAML files. A pack only raises findings while its mode is enabled.

- `rulepacks/uk_eu/uk-medicines-allergies.yaml` covers routes, units,
  frequencies, prescribing code, the allergy check switch, the reaction,
  severity, outcome and allergen lists, and allergy code.
- `rulepacks/uk_eu/uk-clinical-safety-core.yaml` covers result units and flags,
  vitals, decision support, immunisations, C-CDA and FHIR, demographics, and
  terminology.
- `rulepacks/us_onc/onc-certified-criteria.yaml` (22 rules) covers C-CDA,
  FHIR/SMART, CQM, decision support, order entry, demographics, implantable
  devices, Direct, security code, the schema (EHI export), the portal, audit and
  API settings, clinical rules, DSI source attributes, SMART app registrations,
  route and USCDI demographic lists, the DEM layout, and terminology.

These packs are **drafts for clinical review**.

- A user with `sentinel|signoff` must approve each pack under **Rule packs**,
  with their registration number and password.
- Editing a pack changes its SHA-256 fingerprint, so it has to be approved again.
- Local packs can go in `sites/<site>/documents/sentinel/rulepacks/`.

```yaml
pack: { name: my-pack, version: 1, mode: uk_eu, title: My pack }
rules:
  - id: MED-ROUTE
    version: 1
    hazard_area: medicines
    title: Medication route list changed
    watch: { source: list, targets: [drug_route] }   # or global + to_value, file path prefixes, layout, clinical_rule, terminology
    fields: [title, codes, notes, mapping, activity] # optional: only these fields count
    when: [added, removed, modified]                 # optional
    suggest: { severity: considerable, hazard: "A route is coded differently from what the prescriber chose." }
    modes:
      uk_eu: { safety_case_section: Medicines management }
      us_onc: { criteria: ["(a)(1)", "(b)(1)"], test_tool: schematron, sed_review: true, obligation: "Re-validate the C-CDA." }
```

In a US ONC pack, `test_tool` is one of `inferno`, `cypress`, `schematron`,
`direct`, `ehi_export` or `manual`. A file rule without `criteria` takes them
from the criteria map (`src/Modes/UsOnc/CriteriaMap.php`, seeded from
`docs/architecture/compliance.md`). A rule whose criteria include a (g)(3)
SED-covered criterion ((a)(1), (a)(2), (a)(5), (a)(14) or (b)(11)) always asks for
SED review.

## Review workflow

The states are Open, Assessed, Mitigated, Accepted and Signed off. "Not a hazard"
leads straight to Signed off.

- **Assessed** needs the hazard, cause, effect, possible harm, existing controls,
  severity and likelihood. The initial risk comes from the 5×5 matrix.
- **Mitigated** needs at least one added control and a residual rating.
- **Accepted** is only allowed at a rating of 3 or less, and a rating of 3
  needs a written justification. A rating of 4 or 5 cannot be accepted.
- **Signed off** needs `sentinel|signoff`, a professional registration number
  and the user's password. The person whom the audit log names as having made
  the change cannot sign it off.
- Each finding's history is a SHA-256 hash chain, and the page shows whether
  the chain is intact.
- A further change to an open finding is added to its history. A change to a
  signed-off item raises a new finding that links back to the old one.
- Due dates are set by rating: 4–5 within 1 day, 3 within 7, and 1–2 within 30.
  You can change these in Settings.

### US ONC findings

A US ONC finding shows its criteria, the obligation and the test that shows each
criterion still works. On top of the steps above:

- **Assessed** and **Not a hazard** also need the **certification impact**: none,
  re-test, or re-test and notify the ONC-ACB. When the finding asks for SED
  review, they also need an answer to "does the SED evidence still describe this
  workflow?", with a note if it doesn't.
- **Re-tests** are recorded per criterion with the tool, version, outcome, date
  and where the evidence is kept. The person who made the change cannot record a
  pass. A later failure cancels an earlier pass.
- **Certification lead approval**: when dual sign-off is on (the default), a user
  with `sentinel|signoff` approves the re-test results with their password. They
  must not be the person who made the change, and every criterion must have
  passed.
- **Signed off** needs, when a re-test is required, a passing re-test for every
  criterion and the lead's approval by someone other than the signer. When the
  ONC-ACB must be told, it also needs the notification's reference. The signer
  enters a credential or role instead of a registration number.
- Each finding is tagged with its Real World Testing year.

## When scans run

- Hourly, as the background service `Sentinel_Scan`. The readiness checks of
  each enabled mode also run once a day.
- Before and after a database upgrade (`sql_upgrade.php`). These changes are
  attributed to "upgrade".
- After a terminology import. These changes are attributed to "import".
- On demand, with **Scans → Scan now** or `bin/console sentinel:scan`.
  `bin/console sentinel:readiness` runs the readiness checks.

A MySQL named lock stops two scans running at once. When exactly one user has
an `edit_list` audit-log entry for a pick list since the last scan, that user
is recorded as the person who made the change.

## Readiness (UK & EU)

There are 13 checks across clinical safety, data protection, technical security,
interoperability, accessibility and the EU EHDS. Each one is automatic, needs an
attestation, or depends on #15760 (value-set bindings). Attestations record what
was confirmed, a reference to the evidence, and the date they expire.

## Readiness (US ONC)

| ID | Check | How |
|---|---|---|
| ONC-01 | Installed core files match the certified release | Auto: file fingerprints against a release manifest |
| ONC-02 | No open findings rated 4–5, none overdue, re-tests complete | Auto |
| ONC-03 | RxNorm, SNOMED CT and ICD-10 releases are current (default 12 months) | Auto |
| ONC-04 | Active rules and enabled predictive DSI apps have (b)(11) source attributes | Auto |
| ONC-05 | Changes to SED-covered workflows are reviewed | Auto |
| ONC-06 | Audit logging, break-glass and API logging are on | Auto |
| ONC-07 | Every enabled SMART app has been reviewed (with write-scope counts) | Attest |
| ONC-08 | This year's Real World Testing plan is submitted | Attest |
| ONC-09 | Rule pack approvals and review history exist as (g)(4) QMS evidence | Auto |
| SAFER-* | Annual self-assessment, one per 2025 SAFER Guide (eight guides) | Attest |

**Release manifests.** ONC-01 compares the fingerprints from the last scan with
`openemr-<version>.json`. It looks first in
`sites/<site>/documents/sentinel/manifests/`, then in the module's `manifests/`.
To make one, run `bin/console sentinel:manifest` on an unmodified copy of the
release. Without a manifest the check reports "Not checked". Running a version
other than the certified 8.1.0 is noted in the result.

## Reports

- **Hazard log**: every finding as CSV, for your organisation's hazard log.
- **Safety change report** (UK & EU): a printable appendix for a period, to use
  with a DCB0129 or DCB0160 safety case report.
- **Certified-criteria change report** (US ONC): changes grouped by criterion
  with their certification impact, plus the re-test tracker, the SED impact
  list, (b)(11) attribute gaps, certified-build drift and QMS record counts.
  Choose 1 January to 31 December for the Real World Testing year. The criteria
  log is also available as CSV.

A user with signoff permission can sign either report. Signing records a
fingerprint of the report and the OpenEMR version.

## Permissions

The ACL section is `sentinel`, with permissions `view`, `review`, `signoff`
and `admin`. Superusers hold all four. Grant them to other groups under
Administration → ACL.

## Install

1. Put the module in `interface/modules/custom_modules/oe-module-sentinel`.
2. In **Modules → Manage Modules**, register, install and enable it. The
   background service is registered during install and switched on when the
   module is enabled.
3. Open it from **Admin → Clinical Safety Sentinel**. In Settings, choose the
   modes and set the CSO. Approve the packs, then run a first scan.

To upgrade from 0.1.0, replace the files and use **Upgrade** in Manage Modules.
That runs `0_1_0-to-0_2_0_upgrade.sql`, which adds the per-mode finding data and
the re-test table.

## Development

Run these from inside an OpenEMR checkout or container:

```sh
php ../../../../vendor/bin/phpunit -c phpunit.xml             # isolated tests, no database
php ../../../../vendor/bin/phpstan analyse -c phpstan.neon.dist  # level 10 with OpenEMR's custom rules
```

## License

GNU General Public License 3. Author: Jerry Padgett.

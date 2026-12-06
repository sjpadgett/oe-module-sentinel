# Clinical Safety Sentinel

An OpenEMR module that watches clinically relevant configuration, code
and terminology. Changes go into a review queue for your Clinical Safety
Officer (CSO). It gives you a hazard log, a review workflow and signed reports
as evidence for **DCB0129** and **DCB0160** in the UK. There is also a
readiness view for UK and EU requirements.

Sentinel provides evidence for the CSO. It does not decide whether a change is
safe. It does not by itself make an organisation compliant with DCB0129 or
DCB0160.

Status: **0.1.0, phases 1–2** (the base engine plus the UK & EU mode). The US ONC
mode is designed but not built yet.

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

When a scope is scanned for the first time, Sentinel only records its state.
Installing the module, or approving a pack that watches a new list, therefore
does not flood the queue.

Every change is recorded. A **finding** is raised only when a change matches a
rule in an **approved** rule pack.

## Rule packs

Rule packs are YAML files. Two ship in `rulepacks/uk_eu/`:

- `uk-medicines-allergies.yaml` covers routes, units, frequencies,
  prescribing code, the allergy check switch, the reaction, severity, outcome
  and allergen lists, and allergy code.
- `uk-clinical-safety-core.yaml` covers result units and flags, vitals,
  decision support, immunisations, C-CDA and FHIR, demographics, and terminology.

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
```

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

## When scans run

- Hourly, as the background service `Sentinel_Scan`. The UK & EU readiness
  checks also run once a day.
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

## Reports

- **Hazard log**: every finding as CSV, for your organisation's hazard log.
- **Safety change report**: a printable appendix for a period, to use with a
  DCB0129 or DCB0160 safety case report. A user with signoff permission can
  sign it, which records a fingerprint of the report and the OpenEMR version.

## Permissions

The ACL section is `sentinel`, with permissions `view`, `review`, `signoff`
and `admin`. Superusers hold all four. Grant them to other groups under
Administration → ACL.

## Install

1. Put the module in `interface/modules/custom_modules/oe-module-sentinel`.
2. In **Modules → Manage Modules**, register, install and enable it. The
   background service is registered during install and switched on when the
   module is enabled.
3. Open it from **Admin → Clinical Safety Sentinel**. Set the CSO in Settings,
   approve the packs, then run a first scan.

## Development

Run these from inside an OpenEMR checkout or container:

```sh
php ../../../../vendor/bin/phpunit -c phpunit.xml             # isolated tests, no database
php ../../../../vendor/bin/phpstan analyse -c phpstan.neon.dist  # level 10 with OpenEMR's custom rules
```

## License

GNU General Public License 3. Author: Jerry Padgett.

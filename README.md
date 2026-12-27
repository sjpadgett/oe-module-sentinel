# Clinical Safety Sentinel

An OpenEMR module that watches clinically relevant configuration, code
and terminology, and conditions in daily use such as lab results nobody has
reviewed. What it finds goes into a review queue with a hazard log, a review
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

Status: **0.8.1, phases 1–5** (the base engine, the UK & EU mode, the US ONC
mode, pre-upgrade impact, and immediate detection with the clinical task list),
plus pull request reports (from GitHub or inside OpenEMR) and operational
surveillance.

## Demo videos

An eight-part narrated tour, about 19 minutes in all, recorded on OpenEMR 8.6.0 with test data only. Each link downloads an MP4.

| Part | Video | Length | Covers |
|---|---|---|---|
| 1 | [What Sentinel does](https://github.com/sjpadgett/oe-module-sentinel/releases/download/v0.7.2/sentinel-part-1-what-sentinel-does.mp4) | 2:32 | the job it automates, UK & EU and US ONC modes, settings, scans |
| 2 | [Rule packs](https://github.com/sjpadgett/oe-module-sentinel/releases/download/v0.7.2/sentinel-part-2-rule-packs.mp4) | 2:32 | the five packs and 89 rules, how a rule reads, approving a pack |
| 3 | [From a change to sign-off](https://github.com/sjpadgett/oe-module-sentinel/releases/download/v0.7.2/sentinel-part-3-change-to-sign-off.mp4) | 2:37 | a live list edit, the finding and who made it, assessment, control, refused self-sign-off, CSO sign-off |
| 4 | [US ONC certification](https://github.com/sjpadgett/oe-module-sentinel/releases/download/v0.7.2/sentinel-part-4-us-onc-certification.mp4) | 2:02 | affected criteria, recording a re-test, certification lead approval, the ONC report |
| 5 | [Already installed and surveillance](https://github.com/sjpadgett/oe-module-sentinel/releases/download/v0.7.2/sentinel-part-5-already-installed-and-surveillance.mp4) | 2:06 | safety settings already off, shared drug route codes, custom modules, the 11 surveillance checks |
| 6 | [Readiness and reports](https://github.com/sjpadgett/oe-module-sentinel/releases/download/v0.7.2/sentinel-part-6-readiness-and-reports.mp4) | 2:11 | readiness checks, attestations, the hazard log, signing the safety change report |
| 7 | [Upgrades and signed manifests](https://github.com/sjpadgett/oe-module-sentinel/releases/download/v0.7.2/sentinel-part-7-upgrades-and-manifests.mp4) | 1:28 | signed release manifests, local edits an upgrade would overwrite, pre-upgrade findings |
| 8 | [Pull request reports](https://github.com/sjpadgett/oe-module-sentinel/releases/download/v0.7.2/sentinel-part-8-pull-request-reports.mp4) | 3:15 | what a pull request would change, posted as a report on the PR |

## How a change flows

```
Detected ──▶ Finding raised ──▶ Assessed ──▶ Mitigated ──▶ Accepted ──▶ Signed off
 hourly       only if an         hazard,       added          rating 3     password +
 scan         approved rule      harm, 5×5     controls,      or less      registration;
 compares     matches            risk          residual                    never the person
 with last                                     rating                      who made the change

US ONC adds: certification impact · SED review · re-test per criterion ·
             certification lead approval · ONC-ACB reference
```

## Contents

- [Demo videos](#demo-videos)
- [What it watches](#what-it-watches)
- [Getting started](#getting-started)
- [Try it in ten minutes](#try-it-in-ten-minutes)
- [Operational surveillance](#operational-surveillance)
- [Rule packs](#rule-packs)
- [Review workflow](#review-workflow)
- [When scans run](#when-scans-run)
- [Readiness (UK & EU)](#readiness-uk--eu) and [Readiness (US ONC)](#readiness-us-onc)
- [Before an upgrade](#before-an-upgrade)
- [Pull request reports](#pull-request-reports)
- [Reports](#reports)
- [Permissions](#permissions)
- [Development](#development)

## What it watches

Every scan reads each watched source and stores a fingerprint of every item.
It compares the result with the previous scan.

| Source | Scope | Example |
|---|---|---|
| Code files | `files` | `src/`, `library/`, `interface/`, `templates/`, `sql/`, `portal/`, `ccdaservice/` … |
| Custom modules | `module` | each folder in `interface/modules/custom_modules/`: enabled or not, version, one fingerprint of its code |
| Pick lists | `list:<id>` | `drug_route`, `drug_units`, `reaction`, `severity_ccda` |
| Global settings | `global:<name>` | `enable_allergy_check`, `enable_cdr`, `units_of_measurement` |
| Layouts | `layout:<form>` | `DEM` |
| Clinical decision rules | `clinical_rules` | flags, eligibility filters, targets, actions, reminder intervals |
| Terminology | `terminology` | revisions in `standardized_tables_track` |
| SMART apps | `smart_client` | enabled flag, scopes, grant types, DSI type (never secrets or keys) |
| DSI source attributes | `dsi_attribute` | `dsi_source_attributes` of external and predictive DSI apps |

When a scope is scanned for the first time, Sentinel records its state, and no
item in it counts as a change. Installing the module, or approving a pack that
watches a new list, therefore does not flood the queue.

Every change is recorded. A **finding** is raised only when a change matches a
rule in an **approved** rule pack, or when the installed system already has a
condition a rule calls unsafe.

**Already installed.** A system can be unsafe before Sentinel first looks at it,
so every full scan also checks its current state:

- a safety setting that is already off, such as the allergy check;
- two active medication options that share one code. OpenEMR's own *Drug Route*
  list has some: *Each Eye* carries the same code as *IV*;
- each enabled custom module, which needs assessing once; and
- core files that differ from the installed release, when a signed
  [release manifest](#before-an-upgrade) for it is present.

Each condition gets one finding, marked **Already installed**. Once it is signed
off, only a change raises it again. Sentinel can't tell whether a decision rule
or a code mapping was clinically right to begin with; that takes a reviewer.

## Getting started

1. **Install.** Use one of these:

   - **ZIP.** Download `oe-module-sentinel-X.Y.Z.zip` from the
     [latest release](https://github.com/sjpadgett/oe-module-sentinel/releases/latest)
     and unzip it in `interface/modules/custom_modules/`. Don't use GitHub's
     "Source code" ZIP: its folder has the wrong name.
   - **Composer.** From the OpenEMR folder, run:

     ```sh
     composer require sjpadgett/oe-module-sentinel --update-no-dev
     ```

     OpenEMR's module installer puts it in the right folder. An OpenEMR upgrade
     that replaces `composer.json` drops this entry, so run the command again
     afterwards. Sentinel's data is in the database and is not affected.
   - **Git**, for development:

     ```sh
     cd interface/modules/custom_modules
     git clone https://github.com/sjpadgett/oe-module-sentinel.git
     ```

   The folder must be named `oe-module-sentinel`. Use the same method each time
   you update. With the ZIP, delete the old folder first so no old files are left
   behind. Keep your own rule packs, keys and manifests in
   `sites/<site>/documents/sentinel/`, because an update replaces the module folder.

   Then in **Modules → Manage Modules**, register, install and enable it. The
   background service is registered during install and switched on when the
   module is enabled. To upgrade from an earlier Sentinel, replace the files
   and use **Upgrade** in Manage Modules. That runs the
   `X_Y_Z-to-A_B_C_upgrade.sql` scripts: 0.2.0 adds per-mode finding data and
   the re-test table, and 0.3.0 adds the pre-upgrade finding columns. 0.4.0
   needs no database change, 0.4.1 gives each global setting its own state
   scope, 0.5.0 records what each signed report covers, and 0.7.0 adds the
   surveillance results. 0.7.1 to 0.7.3 need no database change. After 0.7.3,
   approve version 6 of `uk-clinical-safety-core`, version 7 of
   `onc-certified-criteria` and version 2 of `onc-operational-surveillance`.
   0.8.0 adds the table that keeps pull request reports run from OpenEMR.
   After 0.8.0, approve version 7 of `uk-clinical-safety-core` and version 8
   of `onc-certified-criteria`. 0.8.1 needs no database change.
2. **Open it** from **Admin → Clinical Safety Sentinel**.
3. **Settings.** Tick the modes you need. Choose the Clinical Safety Officer and
   their registration number. Adjust the decision deadlines if your clinical risk
   management plan says otherwise. With US ONC on, decide whether a separate
   certification lead must approve re-tests (on by default) and the maximum
   terminology age (12 months by default). Where OpenEMR has the clinical task
   list, choose the queue that gets a task for each new finding. Under
   **Appearance**, pick the theme: follow the OpenEMR theme (the default), light,
   dark, or match each viewer's device. It applies to every Sentinel page for all
   users; printed reports are always light. The icon at the top right of every
   page narrows the page or widens it to the full window, and each browser
   remembers that choice.
4. **Permissions.** Under **Administration → ACL**, grant the `sentinel`
   permissions to the right groups (see [Permissions](#permissions)).
   Superusers already hold all four.
5. **Approve rule packs.** On **Rule packs**, a user with sign-off permission
   reads each pack and approves it with their password.
6. **First scan.** On **Scans**, press **Scan now**. This records the starting
   point and raises anything unsafe already installed. After that, scans run hourly on their own.

### Uninstall or reset

Reset removes everything Sentinel created: every `mod_sentinel_` table (the
hazard log, findings, attestations and signed reports with them), the
`sentinel` permissions and any group grants of them, and the scheduled scan.
**It cannot be undone.** Export the hazard log first if you need to keep it.

In **Modules → Manage Modules**:

1. **Disable** Sentinel.
2. **Unregister** it (the bin icon). This alone keeps all data.
3. **Register** it again. The Reset icon now appears next to it.
4. **Reset** it and confirm. Sentinel refuses while it is enabled.
5. To start again, **Install** and **Enable** it as in Getting started.

Files under `sites/<site>/documents/sentinel/` (trusted keys, local packs,
release manifests) are left in place; delete that folder by hand if you want
them gone. To remove the module entirely, also delete its folder from
`interface/modules/custom_modules/`.

## Try it in ten minutes

1. In **Settings**, turn on the mode you want to try. Approve its pack under
   **Rule packs**, then press **Scan now** once to set the starting point.
2. Make a change Sentinel watches. For example:
   - in **Admin → Forms → Lists**, open *Drug Route* and change a code;
   - in **Admin → System → API Clients**, change a SMART app's scopes; or
   - turn off audit logging in Globals.
3. Press **Scan now** again. The change appears in **Review queue** as a new
   finding, showing what changed before and after.
4. Open it, fill in the assessment and move it through to Accepted. In US mode,
   record a passing re-test for each criterion.
5. Sign off as a different user from the one who made the change. In US mode
   with dual sign-off, a certification lead approves the re-tests first, and
   that lead can't also sign off.
6. Open **Reports** and print the report for today's period. Your finding is
   there with its full trail.

To test sign-off properly you need at least two users with `sentinel|signoff`,
because one person can't both make and approve a change. Put back anything you
changed afterwards. That change shows up as a finding too.

## Operational surveillance

Changes are not the only risk. Every full scan also counts eleven conditions in
daily use and raises a finding when one passes the limit set in an approved
rule pack. **Surveillance** shows the latest result of each.

| Check | Counts | Starting limit |
|---|---|---|
| Panic lab results | reports with a panic value, not marked reviewed | 1 day |
| Abnormal lab results | reports with any abnormal flag, not marked reviewed | 7 days |
| Orders with no result | orders sent to a lab electronically, with no report | 14 days |
| Lab files waiting | files left in a lab's local results folder: not imported, or the patient was not matched | 2 days |
| Direct messages | failed, or never confirmed by the recipient's system | failed at once; unconfirmed 1 day |
| Imported care summaries | C-CDA and CCD documents waiting for approval in Care Coordination | 7 days |
| Patient submissions | portal and app submissions waiting for review, not payments | 7 days |
| Emails | failed, or still in the queue | 1 day |
| Referrals | referrals with no reply date | 42 days |
| Duplicate patients | patients scored as near-certain duplicates, not marked unique | any |
| Background services | services already due at the last scheduled scan that still have not run | 2 hours |

**The limits are examples, not clinical guidance.** Set the ones your
organisation accepts before approving the packs. Copy
`uk-operational-surveillance.yaml` or `onc-operational-surveillance.yaml` to
`sites/<site>/documents/sentinel/rulepacks/`, keep its `name`, and change the
limits in the copy. The copy is used instead of the shipped pack, and
approving it approves its limits.

```yaml
watch:
  source: operation
  targets: [critical_results_unreviewed]
  limits: { older_than_hours: 24, within_days: 365, max: 0 }
```

An item counts once it has waited `older_than_hours`, unless it is older than
`within_days` (0 counts them all). A finding is raised when more than `max` count.
`within_days` keeps old imported history from hiding a new problem. Items it
leaves out are **not counted anywhere**, so look through them once yourself.

- **One finding per problem.** A check that stays over its limit is not raised
  again unless its count doubles, and by at least five. When it is back within
  the limit, the finding's history says so, and the finding stays open until
  someone reviews it.
- **No patient data.** Only totals, dates and service names are stored. Each
  check says where in OpenEMR to find the records themselves.
- **A check that fails is never green.** It shows **Could not check**. A check
  with no data in OpenEMR shows **Nothing to check**.

What these checks cannot see:

- result files at labs that use SFTP or a web service;
- e-prescriptions that failed to send, and failed API writes, because OpenEMR
  does not record them in a form Sentinel can count;
- a background service that runs on time but fails each time; and
- anything at all while scans are stopped. CS-06 and ONC-11 report that.

## Rule packs

Rule packs are YAML files. A pack only raises findings while its mode is enabled.

- `rulepacks/uk_eu/uk-medicines-allergies.yaml` (13 rules) covers routes,
  units, frequencies, dose forms, options that share a code, prescribing code, the allergy and drug-drug
  interaction check switches, the reaction, severity, outcome and allergen
  lists, and allergy code.
- `rulepacks/uk_eu/uk-clinical-safety-core.yaml` (22 rules) covers result units
  and flags, vitals, lab order and result code, decision support, immunisations,
  C-CDA and FHIR, demographics, the date and time display format, duplicate
  patient scoring and merge, the code that sets or shows the open patient, terminology, questionnaires, the patient portal,
  database scripts, custom modules, and any other code no rule covers.
- `rulepacks/us_onc/onc-certified-criteria.yaml` (32 rules) covers C-CDA,
  FHIR/SMART, CQM, decision support, order entry, demographics, the code that
  sets or shows the open patient, family history,
  implantable devices, Direct, security code, database scripts (EHI export), the portal, audit,
  sign-in and API settings, the C-CDA, Direct and portal switches, clinical
  rules, DSI source attributes, SMART app registrations, route and USCDI
  demographic lists, options in them that share a code, the DEM layout,
  terminology, custom modules, and any other code no rule covers.
- `rulepacks/uk_eu/uk-operational-surveillance.yaml` and
  `rulepacks/us_onc/onc-operational-surveillance.yaml` (11 rules each) cover
  [operational surveillance](#operational-surveillance).

These packs are **drafts for clinical review**.

- A user with `sentinel|signoff` must approve each pack under **Rule packs**,
  with their registration number and password.
- Editing a pack changes its SHA-256 fingerprint, so it has to be approved again.
- Local packs can go in `sites/<site>/documents/sentinel/rulepacks/`. A local
  pack with the same name and mode as a shipped one **replaces** it, and Rule
  packs says so. It does not pick up later changes to the shipped pack, so
  compare the two after each upgrade.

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

Other `watch` keys:

- `to_value: "0"` means "switched off". It matches an empty value too, which is
  how OpenEMR stores an unticked setting. The rule also checks the installed value.
- `existing: present` raises each matching item already installed, once.
  `existing: shared_code` raises codes that several active options of a list share.
- `where: { enabled: "1" }` limits a rule to items that have this value before or
  after the change.
- `exclude: [...]` leaves out items or file path prefixes.
- `fallback: true` makes a rule apply only when no other rule of its mode matches.
  Its findings are grouped by the target that matched, not raised per file.

**Unclassified code.** `CODE-UNCLASSIFIED` is the fallback for the UK & EU mode, and
`ONC-UNCLASSIFIED` for US ONC: a changed or new core file that no other rule of
the mode covers still reaches the review queue. If it has no clinical impact, record why with **Not a hazard**. Read its
`exclude` list when approving the pack: those folders (billing, themes, fonts …)
are treated as having no direct clinical role.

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

- **The moment it is saved**, for pick lists, global settings, layouts and
  decision rules, where OpenEMR reports these saves (see below). The changes
  the save made are attributed to the user who saved, as "saved_by".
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

**Immediate detection.** Newer OpenEMR versions dispatch an event when an
administrator saves a pick list, the global settings, a layout or a decision
rule (`configuration.list_options_saved`, `configuration.globals_saved`,
`configuration.layout_saved`, `configuration.clinical_rule_saved`). Sentinel
notes what was saved and by whom. When the request ends, it scans only those
scopes, so the save is never slowed, and a finding is raised straight away.

- Only the items the save changed are attributed to the user. Any other
  difference found in the same scope, such as a direct database edit, is
  attributed as usual.
- A scope that has never been scanned is left for the next full scan to
  baseline.
- A save scan, like an impact run, doesn't count as the last full scan, so it
  doesn't shorten the next scan's audit-log window.
- On older OpenEMR versions nothing changes: the hourly scan finds every change.
  **Settings** shows which applies.

**Clinical task list.** Where OpenEMR has the clinical task list (#15721),
choose a queue in **Settings** and each new finding, pre-upgrade findings
included, gets one task there. The task is keyed `sentinel:finding:<id>`, due
when the finding is, and urgent or ASAP for a major or catastrophic suggested
severity. Signing the finding off completes it. The finding's history records
the task.

## Readiness (UK & EU)

There are 16 checks across clinical safety, data protection, technical security,
interoperability, accessibility and the EU EHDS. Each one is automatic, needs an
attestation, or depends on #15760 (value-set bindings). Attestations record what
was confirmed, a reference to the evidence, and the date they expire.

The clinical safety checks are:

| ID | Check |
|---|---|
| CS-01 | A Clinical Safety Officer is named, with their registration |
| CS-02 | No open findings rated 4–5, and none overdue |
| CS-03 | A signed safety change report covers the installed system as it is now |
| CS-04 | Clinical risk management plan on file (attested) |
| CS-05 | Every finding has been assessed |
| CS-06 | A full scan completed in the last 24 hours, and every UK & EU pack is approved |
| CS-07 | [Operational checks](#operational-surveillance) are within their approved limits |

**CS-03** compares the system with what the report covered when it was signed. It
is a gap while a clinically relevant change since then is not signed off, and
partial once every such change is signed off but no new report is signed, or when
the rule packs or the watched items have changed. A report signed before 0.5.0
has no record of what it covered, so sign a new one.

CS-02, CS-03, CS-05 and CS-07 are never **Met** while CS-06 is a gap. They show **Not
checked**, because no findings means little when scans aren't running.

## Readiness (US ONC)

| ID | Check | How |
|---|---|---|
| ONC-01 | Installed core files match the certified release | Auto: file fingerprints against a release manifest |
| ONC-02 | No open findings rated 4–5, none unassessed or overdue, re-tests complete | Auto |
| ONC-03 | RxNorm, SNOMED CT and ICD-10 releases are current (default 12 months) | Auto |
| ONC-04 | Active rules and enabled predictive DSI apps have (b)(11) source attributes | Auto |
| ONC-05 | Changes to SED-covered workflows are reviewed | Auto |
| ONC-06 | Audit logging, break-glass and API logging are on | Auto |
| ONC-07 | Every enabled SMART app has been reviewed (with write-scope counts) | Attest |
| ONC-08 | This year's Real World Testing plan is submitted | Attest |
| ONC-09 | Rule pack approvals and review history exist as (g)(4) QMS evidence | Auto |
| ONC-10 | A signed certified-criteria change report covers the installed system as it is now | Auto |
| ONC-11 | A full scan completed in the last 24 hours, and every US ONC pack is approved | Auto |
| ONC-12 | [Operational checks](#operational-surveillance) are within their approved limits | Auto |
| SAFER-* | Annual self-assessment, one per 2025 SAFER Guide (eight guides) | Attest |

**ONC-10** works as [CS-03](#readiness-uk--eu) does, for the certified-criteria
report. ONC-01, ONC-02, ONC-05, ONC-10 and ONC-12 are never **Met** while ONC-11
is a gap.
A certified-criteria report signed before 0.6.0 has no record of what it covered,
so sign a new one.

**Release manifests.** ONC-01 compares the fingerprints from the last scan with
the release manifest of the installed version (see
[Before an upgrade](#before-an-upgrade)). Without a manifest signed by a
trusted key, the check reports "Not checked". Running a version other than the certified 8.1.0 is noted in the
result.

## Before an upgrade

The **Upgrades** screen (or `bin/console sentinel:impact --target=8.2.0`) shows
what upgrading to a release will change before you run it.

**Release manifests.** A manifest describes one OpenEMR release: the SHA-256
fingerprint of every core file, and the watched rows (pick lists, layouts,
globals, decision rules) that each `sql/X-to-Y_upgrade.sql` script writes. It
carries a checksum of its own content, and a manifest whose checksum doesn't
match is refused.

**Signatures.** A checksum shows a manifest is intact, but anyone can build
one from a modified copy of OpenEMR. So manifests are also signed (Ed25519),
and Sentinel trusts a manifest only when a key it trusts signed it:

- **Upload** (**Upgrades → Add a manifest**) accepts only a manifest signed by
  a trusted key. A Sentinel administrator can't make a modified build look
  like the release.
- **ONC-01 and the ONC report** use only a signed manifest. An unsigned one
  copied into the manifests folder is reported as "not signed by a key this
  site trusts", and the build is not checked.
- **Impact reports** also work from an unsigned manifest, with a warning.
- **Trusted keys** are `<name>.pub` files in the module's `keys/` folder
  (`sentinel-release.pub`, the key the release workflow signs with) and in
  `sites/<site>/documents/sentinel/keys/`. Nothing in the web interface writes
  to either folder; adding a key takes access to the server.

Getting manifests:

- The [Release manifests](.github/workflows/release-manifests.yml) workflow
  builds and signs one for each OpenEMR release tag and attaches them to
  Sentinel's GitHub releases. It also adds a build attestation, which you can
  check with
  `gh attestation verify openemr-8.1.0.json -R sjpadgett/oe-module-sentinel`.
- To build and sign your own, create a site key with
  `php bin/manifest-key.php --secret=<file> --public=<name>.pub`, put the
  `.pub` file in `sites/<site>/documents/sentinel/keys/`, and keep the secret
  key off the server. Then run `bin/console sentinel:manifest --sign-key=<file>`
  on an unmodified copy of a release, or
  `php bin/build-manifest.php --root=<checkout> --out=<file> --sign-key=<file>`
  without OpenEMR running.

**The impact report** compares three sets of files: what is installed (the last
scan), the installed release's manifest, and the target's manifest.

- **Core files changed** by the upgrade, and the approved rules they trigger.
- **Settings changed** by the database upgrade scripts that will run, and the
  rules they trigger. A statement that names a whole list (for example, a
  `DELETE` with no option ID) is shown, and checked after the upgrade. A
  statement that names no list, layout or setting at all is listed for review
  by hand.
- **Local changes overwritten**: files this site changed that the target
  release ships, whether or not the release changed them, since the upgrade
  installs every file. Each needs re-applying or retiring deliberately, and the
  revert is run through the rules like any other change.
- Results by hazard area and, in US ONC mode, by certified criterion.
- Without a manifest for the installed version, the installed files are
  compared with the target directly, so local changes can't be told apart.

**Pre-upgrade findings.** **Raise pre-upgrade findings** creates one finding per
rule and item, so the CSO or certification lead can assess it before the
upgrade. Running it again raises nothing twice. The scan during the upgrade
then checks each one:

- The change happened as predicted (the same file fingerprint, or the setting
  changed): the finding is marked **Confirmed by the upgrade**.
- The change differs from the prediction: this is added to the finding's
  history, or a new finding is raised if the old one is already signed off.


## Pull request reports

Sentinel can run an OpenEMR pull request through the same rule packs before it is
merged. The report lists, for UK & EU and US ONC, each rule triggered, the hazard
to consider and its suggested severity. For US ONC it adds the certified criteria,
what to re-test, and the SAFER Guides the change falls under.

It reads more than file names:

- **Database scripts**: the pick list options, layout fields and decision rules
  that statements added to an upgrade script write, and rows that differ in
  `sql/database.sql`, so a swapped code is named by option.
- **Setting defaults** changed in `library/globals.inc.php`, such as a safety
  check that would be off on a new installation.
- **Custom modules**, as one entry each.
- **Browser code** in `public/js/`. A scan of an installed system does not read
  this folder, so there only a pull request report covers it.

It shows what to review, not whether the change is safe.

**In OpenEMR**, on the **Pull requests** tab:

- **Find one.** The tab lists open pull requests in the repository
  (`openemr/openemr` by default) with the label **Status: Needs Informatics
  Review**, newest activity first, with each one's last report. Change the label,
  clear it to see every open pull request, or add search words and GitHub
  qualifiers such as `author:name`. Or run one by number or pasted link.
- **Run a report.** Sentinel reads the pull request from GitHub over HTTPS, so the
  site needs no git checkout, and checks it against the versions of the rule packs
  **approved on this site** for its enabled modes. The result therefore matches
  what this site's scans watch. Packs of an enabled mode waiting for approval are
  named on the page and in the report as not checked. Each report is kept, with
  who ran it and the commit it checked.
- **Comment it to the pull request.** **Comment report to pull request** posts
  the report with the GitHub token in Settings. If that token already left a
  Sentinel report there, that comment is updated rather than adding another. It
  is refused when the pull request has new commits since the report, so an old
  report is never posted as current. **Copy Markdown** is there for pasting by
  hand.

Running a report or commenting needs `review` permission. The site must be able to
reach `api.github.com` and `raw.githubusercontent.com`. Without a token GitHub
allows 60 requests an hour and 10 searches a minute from one address: a report
takes two requests, plus one for every 100 files, and file text does not count.
Under **Settings → Pull request reports**, add a fine-grained token: read-only
access to pull requests and contents raises the limits and reads private
repositories, and write access to pull requests is needed to comment. It is stored
encrypted.

The other ways below involve no site, database or approval: they use the rule
packs in this repository as they are.

**On your computer**, from a module installed in an OpenEMR git checkout:

```bash
php bin/pr-impact.php --repo=../../../.. --pr=16205 --remote=upstream --base=upstream/master
php bin/pr-impact.php --repo=../../../.. --base=upstream/master --head=my-branch
```

`--modes=us_onc` uses one set of packs, and `--format=json` gives the report as
data. If the checkout has no `vendor/`, pass `--autoload=<vendor/autoload.php>`
from one that does.

**On GitHub, for any OpenEMR pull request**: run the
[Pull request impact](.github/workflows/pr-impact.yml) workflow in this repository
with its number. The report goes to the job summary and a downloadable file;
nothing is posted.

**On every pull request** of a repository, add a workflow:

```yaml
name: Clinical impact
on: pull_request_target
permissions:
  contents: read
  pull-requests: write
jobs:
  impact:
    runs-on: ubuntu-latest
    steps:
      - uses: sjpadgett/oe-module-sentinel@v0.8.1
        with:
          comment: true
```

`pull_request_target` is what allows a comment on a pull request from a fork. It is
safe here because the action reads the change from git and never checks it out or
runs it. Don't add a step that does. Without `comment`, use `on: pull_request` and
`contents: read`; the report is in the job summary.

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
fingerprint of the report and the OpenEMR version. It also
records the system it covers: the last change in its period, a fingerprint of
each watched source, and the approved rule packs. It can be signed only after a
scan has completed.

## Permissions

The ACL section is `sentinel`. Superusers hold all four permissions. Grant them
to other groups under Administration → ACL.

| Permission | Allows |
|---|---|
| `view` | See the queue, findings, readiness and reports |
| `review` | Assess, mitigate and accept findings; add controls; record re-tests; run pull request reports and post them as comments |
| `signoff` | Sign off findings and reports, approve rule packs, approve certification, record attestations |
| `admin` | Change settings; run a scan or the readiness checks on demand; add release manifests and raise pre-upgrade findings |

## Development

Run these from inside an OpenEMR checkout or container:

```sh
php ../../../../vendor/bin/phpunit -c phpunit.xml             # isolated tests, no database
php ../../../../vendor/bin/phpstan analyse -c phpstan.neon.dist  # level 10 with OpenEMR's custom rules
```

## License

GNU General Public License 3. Author: Jerry Padgett.

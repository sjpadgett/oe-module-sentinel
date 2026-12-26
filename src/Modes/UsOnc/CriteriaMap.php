<?php

/**
 * Maps OpenEMR code paths to the 45 CFR 170.315 criteria they can affect and
 * the test that shows each criterion still works.
 *
 * Seeded from docs/architecture/compliance.md for the OpenEMR 8.1.0 certified
 * product (CHPL listing 11757). CHPL is authoritative: confirm the current
 * criteria at https://chpl.healthit.gov before relying on this map.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\UsOnc;

final class CriteriaMap
{
    public const CHPL_LISTING = '11757';
    public const CERTIFIED_VERSION = '8.1.0';

    /** Criteria covered by (g)(3) safety-enhanced design that OpenEMR certifies. */
    public const SED_CRITERIA = ['(a)(1)', '(a)(2)', '(a)(5)', '(a)(14)', '(b)(11)'];

    private const SECURITY = ['(d)(1)', '(d)(2)', '(d)(3)', '(d)(4)', '(d)(5)', '(d)(6)', '(d)(7)', '(d)(8)', '(d)(9)', '(d)(12)', '(d)(13)'];

    /**
     * @var list<array{area: string, prefixes: list<string>, criteria: list<string>, obligation: string, tool: TestTool}>
     */
    private const ENTRIES = [
        [
            'area' => 'C-CDA',
            'prefixes' => ['src/Services/Cda/', 'src/Cda/', 'interface/modules/zend_modules/module/Carecoordination/', 'ccdaservice/'],
            'criteria' => ['(b)(1)', '(g)(6)'],
            'obligation' => 'Re-run Schematron validation and compare with the reference C-CDA files; attach the results.',
            'tool' => TestTool::Schematron,
        ],
        [
            'area' => 'FHIR and SMART',
            'prefixes' => ['src/FHIR/', 'src/Services/FHIR/', 'src/RestControllers/', 'apis/', 'oauth2/', 'interface/smart/', 'src/Common/Auth/OpenIDConnect/'],
            'criteria' => ['(g)(7)', '(g)(9)', '(g)(10)'],
            'obligation' => 'Re-run the ONC Inferno (g)(10) test kit; attach the result.',
            'tool' => TestTool::Inferno,
        ],
        [
            'area' => 'CQM',
            'prefixes' => ['src/Cqm/', 'library/classes/rulesets/'],
            'criteria' => ['(c)(1)', '(c)(2)', '(c)(3)', '(g)(2)'],
            'obligation' => 'Re-run Cypress for the certified CQMs (CMS22, 69, 122, 124, 125, 127, 130, 138, 147, 165).',
            'tool' => TestTool::Cypress,
        ],
        [
            'area' => 'Decision support',
            'prefixes' => ['library/clinical_rules.php', 'src/ClinicalDecisionRules/', 'src/Services/DecisionSupportInterventionService.php', 'interface/super/rules/'],
            'criteria' => ['(b)(11)'],
            'obligation' => 'Check source attributes are still shown and editable, and review the SED evidence.',
            'tool' => TestTool::Manual,
        ],
        [
            'area' => 'Order entry',
            'prefixes' => ['interface/forms/procedure_order/', 'interface/drugs/', 'controllers/C_Prescription.class.php', 'library/classes/Prescription.class.php', 'src/Services/PrescriptionService.php', 'src/Services/DrugService.php'],
            'criteria' => ['(a)(1)', '(a)(2)'],
            'obligation' => 'Run the CPOE test procedure for medications and labs; review the SED evidence.',
            'tool' => TestTool::Manual,
        ],
        [
            'area' => 'Open patient',
            'prefixes' => [
                'library/pid.inc.php',
                'library/encounter.inc.php',
                'library/ajax/set_pt.php',
                'library/ajax/unset_session_ajax.php',
                'src/Common/Session/PatientSessionUtil.php',
                'src/Common/Session/EncounterSessionUtil.php',
                'src/Tabs/Patient',
                'interface/main/finder/',
                'interface/main/tabs/main.php',
                'interface/main/tabs/js/frame_proxies.js',
                'interface/main/tabs/js/patient_data_view_model.js',
                'interface/main/tabs/js/tabs_view_model.js',
                'interface/main/tabs/templates/patient_data_template.php',
                'public/js/patient-tabs/',
                'templates/interface/main/tabs/patient_',
                'templates/patient_finder/',
                'templates/patient_tabs/',
            ],
            'criteria' => ['(a)(1)', '(a)(2)', '(a)(5)'],
            'obligation' => 'Switch between two patients while a form and an order are open, and confirm each saves to the right chart; run the CPOE and demographics test procedures; review the SED evidence.',
            'tool' => TestTool::Manual,
        ],
        [
            'area' => 'Electronic signatures',
            'prefixes' => ['library/ESign/', 'interface/esign/', 'src/Common/ESign/'],
            'criteria' => ['(d)(4)'],
            'obligation' => 'Sign and lock an encounter form, confirm it can no longer be edited, then append an amendment and confirm it is shown with the original; run the amendments test procedure.',
            'tool' => TestTool::Manual,
        ],
        [
            'area' => 'Encounter form data',
            'prefixes' => ['interface/forms/LBF/', 'library/forms.inc.php', 'src/Services/LBF/', 'templates/lbf-statements/', 'public/js/lbf-statements/'],
            'criteria' => ['(b)(1)', '(b)(10)'],
            'obligation' => 'If any LBF field is mapped into the C-CDA, generate a C-CDA for an encounter that uses the form and re-run Schematron validation; run an EHI export and confirm the form data is complete.',
            'tool' => TestTool::Manual,
        ],
        [
            'area' => 'Encounter form list',
            'prefixes' => [
                'interface/patient_file/encounter/encounter_top.php',
                'interface/patient_file/encounter/encounter_bottom.php',
                'interface/patient_file/encounter/forms.php',
                'interface/patient_file/encounter/load_form.php',
                'interface/patient_file/encounter/view_form.php',
                'src/Events/Encounter/EncounterFormsListRenderEvent.php',
                'templates/encounter/forms/',
            ],
            'criteria' => ['(b)(1)'],
            'obligation' => 'Open an encounter with several saved forms and confirm each is listed once under that encounter and opens with its own data; generate a C-CDA for the encounter and confirm the notes match.',
            'tool' => TestTool::Manual,
        ],
        [
            'area' => 'Page bootstrap',
            'prefixes' => ['interface/globals.php'],
            'criteria' => ['(d)(1)'],
            'obligation' => 'Log in as users with different access, open two patients in turn, and confirm each screen shows the open patient and refuses what the user may not see; run the authentication and access control test procedure.',
            'tool' => TestTool::Manual,
        ],
        [
            'area' => 'Demographics',
            'prefixes' => ['src/Services/PatientService.php', 'interface/patient_file/summary/demographics'],
            'criteria' => ['(a)(5)'],
            'obligation' => 'Run the demographics test procedure (USCDI elements and code sets); review the SED evidence.',
            'tool' => TestTool::Manual,
        ],
        [
            'area' => 'Family health history',
            'prefixes' => ['interface/patient_file/history/'],
            'criteria' => ['(a)(12)'],
            'obligation' => 'Run the family health history test procedure.',
            'tool' => TestTool::Manual,
        ],
        [
            'area' => 'Implantable devices',
            'prefixes' => ['src/Services/DeviceService.php'],
            'criteria' => ['(a)(14)'],
            'obligation' => 'Confirm UDI parsing through AccessGUDID still works; review the SED evidence.',
            'tool' => TestTool::Manual,
        ],
        [
            'area' => 'Direct',
            'prefixes' => ['src/Common/DirectMessaging/'],
            'criteria' => ['(h)(1)', '(b)(1)'],
            'obligation' => 'Re-test Direct send and receive; review trust anchors.',
            'tool' => TestTool::Direct,
        ],
        [
            'area' => 'Privacy and security',
            'prefixes' => ['src/Common/Acl/', 'src/Common/Auth/', 'src/Common/Crypto/', 'src/Common/Logging/', 'src/Common/Session/', 'library/auth.inc.php', 'interface/login/', 'interface/logview/'],
            'criteria' => self::SECURITY,
            'obligation' => 'Security review; confirm the audit log still records the required events.',
            'tool' => TestTool::Manual,
        ],
        [
            'area' => 'EHI export',
            'prefixes' => ['sql/'],
            'criteria' => ['(b)(10)'],
            'obligation' => 'Re-run an EHI export; check the schema documentation (Documentation/EHI_Export) still matches.',
            'tool' => TestTool::EhiExport,
        ],
        [
            'area' => 'Patient portal',
            'prefixes' => ['portal/'],
            'criteria' => ['(e)(3)'],
            'obligation' => 'Run the patient health information capture test procedure.',
            'tool' => TestTool::Manual,
        ],
    ];

    /**
     * Criteria a code path can affect, in map order, without duplicates.
     *
     * @return list<string>
     */
    public function criteriaFor(string $path): array
    {
        $out = [];
        foreach ($this->entriesFor($path) as $entry) {
            foreach ($entry['criteria'] as $criterion) {
                $out[$criterion] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * Every map entry whose prefix the path starts with.
     *
     * @return list<array{area: string, prefixes: list<string>, criteria: list<string>, obligation: string, tool: TestTool}>
     */
    public function entriesFor(string $path): array
    {
        $out = [];
        foreach (self::ENTRIES as $entry) {
            foreach ($entry['prefixes'] as $prefix) {
                if (str_starts_with($path, $prefix)) {
                    $out[] = $entry;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * @return list<array{area: string, prefixes: list<string>, criteria: list<string>, obligation: string, tool: TestTool}>
     */
    public function entries(): array
    {
        return self::ENTRIES;
    }

    /**
     * True when any of the criteria is covered by (g)(3) safety-enhanced design.
     *
     * @param list<string> $criteria
     */
    public static function touchesSed(array $criteria): bool
    {
        return array_intersect($criteria, self::SED_CRITERIA) !== [];
    }
}

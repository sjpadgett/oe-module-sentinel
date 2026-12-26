--
-- Clinical Safety Sentinel tables.
--
-- Run by the OpenEMR module installer through the SQL upgrade service, so the
-- #IfNotTable guards make the script safe to run more than once.
--
-- None of these tables reference patient data.
--

#IfNotTable mod_sentinel_setting
CREATE TABLE `mod_sentinel_setting` (
  `name` VARCHAR(64) NOT NULL,
  `value` TEXT,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB COMMENT='Sentinel settings: enabled modes, CSO, time limits';
#EndIf

#IfNotTable mod_sentinel_state
CREATE TABLE `mod_sentinel_state` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `scope` VARCHAR(128) NOT NULL COMMENT 'e.g. files, list:drug_route, global, clinical_rule',
  `source` VARCHAR(32) NOT NULL,
  `item_key` VARCHAR(255) NOT NULL,
  `content_hash` CHAR(64) NOT NULL,
  `content_json` MEDIUMTEXT COMMENT 'NULL for files: only the hash is kept',
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `scope_item` (`scope`, `item_key`)
) ENGINE=InnoDB COMMENT='Last known state of every watched item';
#EndIf

#IfNotTable mod_sentinel_scan
CREATE TABLE `mod_sentinel_scan` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `trigger_kind` VARCHAR(32) NOT NULL,
  `openemr_version` VARCHAR(32) NOT NULL DEFAULT '',
  `started_at` DATETIME NOT NULL,
  `finished_at` DATETIME DEFAULT NULL,
  `items_scanned` INT NOT NULL DEFAULT 0,
  `scopes_initialised` INT NOT NULL DEFAULT 0,
  `changes_found` INT NOT NULL DEFAULT 0,
  `findings_raised` INT NOT NULL DEFAULT 0,
  `status` VARCHAR(16) NOT NULL DEFAULT 'running',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB COMMENT='One row per scan run';
#EndIf

#IfNotTable mod_sentinel_change
CREATE TABLE `mod_sentinel_change` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `scan_id` BIGINT UNSIGNED NOT NULL,
  `scope` VARCHAR(128) NOT NULL,
  `source` VARCHAR(32) NOT NULL,
  `item_key` VARCHAR(255) NOT NULL,
  `change_kind` VARCHAR(16) NOT NULL,
  `changed_fields` TEXT COMMENT 'JSON list of changed content fields',
  `before_json` MEDIUMTEXT,
  `after_json` MEDIUMTEXT,
  `actor_user_id` BIGINT DEFAULT NULL,
  `attribution` VARCHAR(16) NOT NULL DEFAULT 'unknown',
  `detected_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `scan_id` (`scan_id`),
  KEY `scope_item` (`scope`, `item_key`)
) ENGINE=InnoDB COMMENT='Every detected change to a watched item';
#EndIf

#IfNotTable mod_sentinel_baseline
CREATE TABLE `mod_sentinel_baseline` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kind` VARCHAR(32) NOT NULL,
  `label` VARCHAR(255) NOT NULL DEFAULT '',
  `openemr_version` VARCHAR(32) NOT NULL DEFAULT '',
  `last_change_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `created_by` BIGINT DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB COMMENT='Approved points in the change history';
#EndIf

#IfNotTable mod_sentinel_finding
CREATE TABLE `mod_sentinel_finding` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `change_id` BIGINT UNSIGNED NOT NULL,
  `reopens_finding_id` BIGINT UNSIGNED DEFAULT NULL,
  `mode` VARCHAR(16) NOT NULL,
  `rulepack` VARCHAR(128) NOT NULL,
  `rule_id` VARCHAR(64) NOT NULL,
  `rule_version` INT NOT NULL,
  `hazard_area` VARCHAR(64) NOT NULL,
  `source` VARCHAR(32) NOT NULL,
  `item_key` VARCHAR(255) NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `state` VARCHAR(16) NOT NULL,
  `suggested_severity` VARCHAR(16) NOT NULL,
  `hazard` TEXT,
  `cause` TEXT,
  `effect` TEXT,
  `harm` TEXT,
  `existing_controls` TEXT,
  `severity` VARCHAR(16) DEFAULT NULL,
  `likelihood` VARCHAR(16) DEFAULT NULL,
  `risk_initial` TINYINT DEFAULT NULL,
  `residual_severity` VARCHAR(16) DEFAULT NULL,
  `residual_likelihood` VARCHAR(16) DEFAULT NULL,
  `risk_residual` TINYINT DEFAULT NULL,
  `justification` TEXT,
  `not_hazard_reason` TEXT,
  `safety_case_ref` VARCHAR(255) DEFAULT NULL,
  `due_at` DATETIME DEFAULT NULL,
  `signed_off_by` BIGINT DEFAULT NULL,
  `signed_off_at` DATETIME DEFAULT NULL,
  `signoff_registration` VARCHAR(64) DEFAULT NULL,
  `mode_data_json` MEDIUMTEXT COMMENT 'Mode-specific fields as JSON (US ONC: criteria, certification impact, SED review)',
  `upgrade_target` VARCHAR(32) DEFAULT NULL COMMENT 'Pre-upgrade finding: release it was predicted from',
  `expected_hash` VARCHAR(64) DEFAULT NULL COMMENT 'Pre-upgrade finding: fingerprint the upgrade should produce, or removed',
  `confirmed_change_id` BIGINT UNSIGNED DEFAULT NULL COMMENT 'Pre-upgrade finding: change seen after the upgrade',
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `state` (`state`),
  KEY `rule_item` (`rule_id`, `source`, `item_key`)
) ENGINE=InnoDB COMMENT='Review items: draft hazard log entries';
#EndIf

#IfNotTable mod_sentinel_finding_event
CREATE TABLE `mod_sentinel_finding_event` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `finding_id` BIGINT UNSIGNED NOT NULL,
  `from_state` VARCHAR(16) DEFAULT NULL,
  `to_state` VARCHAR(16) NOT NULL,
  `user_id` BIGINT DEFAULT NULL,
  `at` DATETIME NOT NULL,
  `payload_json` MEDIUMTEXT,
  `prev_hash` CHAR(64) NOT NULL,
  `hash` CHAR(64) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `finding_id` (`finding_id`)
) ENGINE=InnoDB COMMENT='Append-only, hash-chained history of each finding';
#EndIf

#IfNotTable mod_sentinel_control
CREATE TABLE `mod_sentinel_control` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `finding_id` BIGINT UNSIGNED NOT NULL,
  `control_type` VARCHAR(16) NOT NULL,
  `description` TEXT NOT NULL,
  `owner` VARCHAR(255) NOT NULL DEFAULT '',
  `evidence` TEXT,
  `created_by` BIGINT DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `finding_id` (`finding_id`)
) ENGINE=InnoDB COMMENT='Risk controls added to a finding';
#EndIf

#IfNotTable mod_sentinel_rulepack
CREATE TABLE `mod_sentinel_rulepack` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(128) NOT NULL,
  `version` INT NOT NULL,
  `sha256` CHAR(64) NOT NULL,
  `approved_by` BIGINT NOT NULL,
  `approved_at` DATETIME NOT NULL,
  `registration` VARCHAR(64) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `pack_version` (`name`, `version`, `sha256`)
) ENGINE=InnoDB COMMENT='Clinical approval of rule pack versions';
#EndIf

#IfNotTable mod_sentinel_check_result
CREATE TABLE `mod_sentinel_check_result` (
  `check_id` VARCHAR(16) NOT NULL,
  `mode` VARCHAR(16) NOT NULL,
  `status` VARCHAR(16) NOT NULL,
  `detail` TEXT,
  `run_at` DATETIME NOT NULL,
  PRIMARY KEY (`check_id`, `mode`)
) ENGINE=InnoDB COMMENT='Latest result of each readiness check';
#EndIf

#IfNotTable mod_sentinel_attestation
CREATE TABLE `mod_sentinel_attestation` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `check_id` VARCHAR(16) NOT NULL,
  `mode` VARCHAR(16) NOT NULL,
  `user_id` BIGINT NOT NULL,
  `statement` TEXT NOT NULL,
  `evidence_ref` VARCHAR(255) NOT NULL DEFAULT '',
  `attested_at` DATETIME NOT NULL,
  `valid_until` DATE NOT NULL,
  PRIMARY KEY (`id`),
  KEY `check_mode` (`check_id`, `mode`)
) ENGINE=InnoDB COMMENT='Attestations for readiness checks Sentinel cannot verify';
#EndIf

#IfNotTable mod_sentinel_report
CREATE TABLE `mod_sentinel_report` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kind` VARCHAR(32) NOT NULL,
  `period_from` DATETIME NOT NULL,
  `period_to` DATETIME NOT NULL,
  `openemr_version` VARCHAR(32) NOT NULL DEFAULT '',
  `content_sha256` CHAR(64) NOT NULL,
  `signed_by` BIGINT NOT NULL,
  `signed_at` DATETIME NOT NULL,
  `registration` VARCHAR(64) NOT NULL,
  `snapshot_json` MEDIUMTEXT COMMENT 'What a safety change report covers: last change, fingerprints, rule packs',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB COMMENT='Signed safety change reports';
#EndIf

#IfMissingColumn mod_sentinel_report snapshot_json
ALTER TABLE `mod_sentinel_report` ADD COLUMN `snapshot_json` MEDIUMTEXT COMMENT 'What a safety change report covers: last change, fingerprints, rule packs';
#EndIf

#IfMissingColumn mod_sentinel_finding mode_data_json
ALTER TABLE `mod_sentinel_finding` ADD COLUMN `mode_data_json` MEDIUMTEXT COMMENT 'Mode-specific fields as JSON (US ONC: criteria, certification impact, SED review)';
#EndIf

#IfNotTable mod_sentinel_test_result
CREATE TABLE `mod_sentinel_test_result` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `finding_id` BIGINT UNSIGNED NOT NULL,
  `criterion` VARCHAR(32) NOT NULL COMMENT '45 CFR 170.315 criterion, e.g. (b)(1)',
  `tool` VARCHAR(16) NOT NULL,
  `tool_version` VARCHAR(64) NOT NULL DEFAULT '',
  `outcome` VARCHAR(8) NOT NULL,
  `evidence` TEXT NOT NULL,
  `run_at` DATE NOT NULL,
  `recorded_by` BIGINT NOT NULL,
  `recorded_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `finding_id` (`finding_id`)
) ENGINE=InnoDB COMMENT='US ONC criterion re-test results';
#EndIf

#IfMissingColumn mod_sentinel_finding upgrade_target
ALTER TABLE `mod_sentinel_finding` ADD COLUMN `upgrade_target` VARCHAR(32) DEFAULT NULL COMMENT 'Pre-upgrade finding: release it was predicted from';
#EndIf

#IfMissingColumn mod_sentinel_finding expected_hash
ALTER TABLE `mod_sentinel_finding` ADD COLUMN `expected_hash` VARCHAR(64) DEFAULT NULL COMMENT 'Pre-upgrade finding: fingerprint the upgrade should produce, or removed';
#EndIf

#IfMissingColumn mod_sentinel_finding confirmed_change_id
ALTER TABLE `mod_sentinel_finding` ADD COLUMN `confirmed_change_id` BIGINT UNSIGNED DEFAULT NULL COMMENT 'Pre-upgrade finding: change seen after the upgrade';
#EndIf

#IfNotTable mod_sentinel_operation
CREATE TABLE `mod_sentinel_operation` (
  `mode` VARCHAR(16) NOT NULL,
  `rule_id` VARCHAR(64) NOT NULL,
  `status` VARCHAR(16) NOT NULL COMMENT 'ok, breach, not_used or unavailable',
  `item_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `oldest` DATETIME DEFAULT NULL,
  `detail` VARCHAR(1000) NOT NULL DEFAULT '',
  `checked_at` DATETIME NOT NULL,
  `breach_since` DATETIME DEFAULT NULL,
  `raised_count` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Count when a finding was last raised for this breach',
  PRIMARY KEY (`mode`, `rule_id`)
) ENGINE=InnoDB COMMENT='Latest result of each operational check; totals only, no patient data';
#EndIf

#IfNotTable mod_sentinel_pr_report
CREATE TABLE `mod_sentinel_pr_report` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `repository` VARCHAR(140) NOT NULL COMMENT 'owner/name on GitHub',
  `pr_number` INT UNSIGNED NOT NULL,
  `title` VARCHAR(255) NOT NULL DEFAULT '',
  `author` VARCHAR(64) NOT NULL DEFAULT '',
  `pr_state` VARCHAR(16) NOT NULL DEFAULT '' COMMENT 'open, closed or merged when the report ran',
  `head_sha` CHAR(40) NOT NULL,
  `merge_base` CHAR(40) NOT NULL,
  `files_changed` INT UNSIGNED NOT NULL DEFAULT 0,
  `rules_found` INT UNSIGNED NOT NULL DEFAULT 0,
  `packs` VARCHAR(1000) NOT NULL DEFAULT '' COMMENT 'Approved packs the change was checked against, name vN',
  `report_json` MEDIUMTEXT NOT NULL,
  `markdown` MEDIUMTEXT NOT NULL,
  `created_by` INT NOT NULL,
  `created_at` DATETIME NOT NULL,
  `comment_url` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'The pull request comment this report was posted as',
  `commented_by` INT DEFAULT NULL,
  `commented_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `repository_pr` (`repository`, `pr_number`)
) ENGINE=InnoDB COMMENT='Pull request impact reports run from OpenEMR; no patient data';
#EndIf

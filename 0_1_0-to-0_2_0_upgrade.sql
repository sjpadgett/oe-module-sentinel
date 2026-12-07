--
-- Clinical Safety Sentinel 0.1.0 to 0.2.0: US ONC mode.
--
-- Adds per-mode finding data and criterion re-test results. Guarded, so it
-- is safe to run on a site where table.sql already created them.
--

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

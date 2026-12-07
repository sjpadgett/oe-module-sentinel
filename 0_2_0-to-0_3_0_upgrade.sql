--
-- Clinical Safety Sentinel 0.2.0 to 0.3.0: pre-upgrade impact.
--
-- Lets a finding be raised from a release manifest before an upgrade, and
-- linked to the change the scan after the upgrade sees. Guarded, so it is safe
-- to run on a site where table.sql already added the columns.
--

#IfMissingColumn mod_sentinel_finding upgrade_target
ALTER TABLE `mod_sentinel_finding` ADD COLUMN `upgrade_target` VARCHAR(32) DEFAULT NULL COMMENT 'Pre-upgrade finding: release it was predicted from';
#EndIf

#IfMissingColumn mod_sentinel_finding expected_hash
ALTER TABLE `mod_sentinel_finding` ADD COLUMN `expected_hash` VARCHAR(64) DEFAULT NULL COMMENT 'Pre-upgrade finding: fingerprint the upgrade should produce, or removed';
#EndIf

#IfMissingColumn mod_sentinel_finding confirmed_change_id
ALTER TABLE `mod_sentinel_finding` ADD COLUMN `confirmed_change_id` BIGINT UNSIGNED DEFAULT NULL COMMENT 'Pre-upgrade finding: change seen after the upgrade';
#EndIf

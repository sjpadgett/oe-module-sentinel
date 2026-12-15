--
-- Clinical Safety Sentinel 0.4.1 to 0.5.0: what a signed report covers.
--
-- Records the system a signed safety change report describes. Reports signed
-- before this have none, and Readiness asks for a new one. Guarded, so it is
-- safe to run on a site where table.sql already added the column.
--

#IfMissingColumn mod_sentinel_report snapshot_json
ALTER TABLE `mod_sentinel_report` ADD COLUMN `snapshot_json` MEDIUMTEXT COMMENT 'What a safety change report covers: last change, fingerprints, rule packs';
#EndIf

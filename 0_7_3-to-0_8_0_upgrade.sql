--
-- Clinical Safety Sentinel 0.7.3 to 0.8.0: pull request reports run from OpenEMR.
--
-- Keeps each report someone ran, so one that was reviewed can be found again.
-- Guarded, so it is safe to run on a site where table.sql already created it.
--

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

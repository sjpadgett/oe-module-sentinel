--
-- Clinical Safety Sentinel 0.6.0 to 0.7.0: operational surveillance.
--
-- Holds the latest result of each operational check. Guarded, so it is safe to
-- run on a site where table.sql already created the table.
--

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

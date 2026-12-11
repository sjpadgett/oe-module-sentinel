--
-- Clinical Safety Sentinel 0.4.0 to 0.4.1: one state scope per global setting.
--
-- Moves each watched global's last known value from the shared "global" scope
-- to its own "global:<name>" scope, so a setting that stops being watched is no
-- longer scanned as removed. Safe to run more than once, and after a scan has
-- already recorded a setting under its new scope (that newer row is kept).
--

DELETE `old_state` FROM `mod_sentinel_state` AS `old_state`
    INNER JOIN `mod_sentinel_state` AS `new_state`
        ON `new_state`.`scope` = CONCAT('global:', `old_state`.`item_key`)
        AND `new_state`.`item_key` = `old_state`.`item_key`
    WHERE `old_state`.`scope` = 'global';

UPDATE `mod_sentinel_state` SET `scope` = CONCAT('global:', `item_key`) WHERE `scope` = 'global';

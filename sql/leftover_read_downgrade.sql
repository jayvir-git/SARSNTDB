-- Guarded reverse of sql/leftover_read_upgrade.sql.
-- leftover_apply_downgrade() sets @leftover_downgrade_ok only after the
-- supplied expectation matches the registry and the detail rows, including
-- each detail row's source_file. That function drops the three junction
-- tables only after this guard succeeds and while it still holds the
-- maintenance lock. This file has no DROP statement. A client that continues
-- after the guard error does not drop anything. leftover_read is not dropped.
-- Do not run this file by hand.
SELECT IF(@leftover_downgrade_ok = 1, 1, (SELECT 1 FROM (SELECT 1 UNION ALL SELECT 2) downgrade_guard)) AS leftover_downgrade_guard;

-- Reverses a fresh sql/leftover_read.sql install.
-- This is not the guarded downgrade. leftovers_apply_downgrade refuses
-- before any change when a zero-only registration or a legacy key
-- collision would be lost.
DROP TABLE IF EXISTS `leftover_detail_load`;
DROP TABLE IF EXISTS `leftover_detail`;
DROP TABLE IF EXISTS `leftover_file`;
DROP TABLE IF EXISTS `leftover_read_load`;
DROP TABLE IF EXISTS `leftover_read`;

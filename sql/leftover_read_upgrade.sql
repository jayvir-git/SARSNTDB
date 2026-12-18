-- Creates the junction tables beside leftover_read.
-- It does not copy rows and it does not change leftover_read.
-- Backfill is leftover_apply_upgrade(), which checks a privately supplied
-- expectation for the approved key, groups, end, counts, and fingerprint
-- before it writes.
--
-- Before a real migration, dump only the leftover tables that already exist
-- and keep the file outside git. Before upgrade those are leftover_read and,
-- when it is present, leftover_read_load. After upgrade, also dump
-- leftover_detail, leftover_detail_load, and leftover_file.
-- A later import is preserved only by a full dump of every present leftover
-- table. Restoring a legacy-only dump leaves the new tables in place, so the
-- page keeps reading them. Return to the legacy page with
-- leftover_apply_downgrade() after its checks pass.
-- Do not run sql/leftover_read_downgrade.sql by hand.

CREATE TABLE IF NOT EXISTS `leftover_detail` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `nj_size` int(11) NOT NULL,
  `coord_tag` varchar(16) NOT NULL,
  `group_code` varchar(64) NOT NULL,
  `end_side` varchar(8) NOT NULL,
  `sample_name` varchar(128) NOT NULL,
  `read_seq` mediumtext NOT NULL,
  `offset_nt` int(11) NOT NULL,
  `overlap_nt` int(11) NOT NULL,
  `beyond_nt` int(11) NOT NULL DEFAULT 0,
  `repeat_len` int(11) NOT NULL DEFAULT 0,
  `source_file` varchar(255) NOT NULL DEFAULT '',
  `loaded_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_leftover_detail` (`nj_size`, `coord_tag`, `group_code`, `end_side`, `sample_name`, `offset_nt`, `overlap_nt`, `beyond_nt`),
  KEY `idx_leftover_detail_scope` (`nj_size`, `coord_tag`, `group_code`, `end_side`, `offset_nt`, `overlap_nt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `leftover_detail_load` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `load_token` char(32) NOT NULL,
  `nj_size` int(11) NOT NULL,
  `coord_tag` varchar(16) NOT NULL,
  `group_code` varchar(64) NOT NULL,
  `end_side` varchar(8) NOT NULL,
  `sample_name` varchar(128) NOT NULL,
  `read_seq` mediumtext NOT NULL,
  `offset_nt` int(11) NOT NULL,
  `overlap_nt` int(11) NOT NULL,
  `beyond_nt` int(11) NOT NULL DEFAULT 0,
  `repeat_len` int(11) NOT NULL DEFAULT 0,
  `source_file` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_leftover_detail_load_token` (`load_token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `leftover_file` (
  `nj_size` int(11) NOT NULL,
  `coord_tag` varchar(16) NOT NULL,
  `group_code` varchar(64) NOT NULL,
  `end_side` varchar(8) NOT NULL,
  `status` varchar(32) NOT NULL,
  `review_status` varchar(32) NOT NULL DEFAULT '',
  `source_bytes` int(11) NOT NULL DEFAULT 0,
  `row_count` int(11) NOT NULL DEFAULT 0,
  `source_file` varchar(255) NOT NULL DEFAULT '',
  `loaded_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`nj_size`, `coord_tag`, `group_code`, `end_side`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

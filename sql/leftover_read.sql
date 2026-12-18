-- Right-end leftover reads (Jim 2026-12-16). One row per sample, offset, overlap, and
-- beyond-repeat marker. The sequence stays for a later diagram. Row data is unpublished
-- and is loaded from scripts/import_leftovers.py into a file that stays out of git.
-- Reverse with sql/leftover_read_drop.sql.
CREATE TABLE IF NOT EXISTS `leftover_read` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `group_code` varchar(64) NOT NULL,
  `end_side` varchar(8) NOT NULL,
  `sample_name` varchar(128) NOT NULL,
  `read_seq` varchar(512) NOT NULL,
  `offset_nt` int(11) NOT NULL,
  `overlap_nt` int(11) NOT NULL,
  `beyond_nt` int(11) NOT NULL DEFAULT 0,
  `repeat_len` int(11) NOT NULL,
  `source_file` varchar(255) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_leftover_read` (`group_code`,`end_side`,`sample_name`,`offset_nt`,`overlap_nt`,`beyond_nt`),
  KEY `idx_leftover_read_group` (`group_code`,`end_side`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Empty staging table for scripts/import_leftovers.py. The importer fills it and
-- copies into leftover_read only when every staged row is present. Creating it
-- does not change leftover_read. Reverse with sql/leftover_read_drop.sql.
CREATE TABLE IF NOT EXISTS `leftover_read_load` LIKE `leftover_read`;

-- Junction rows live here. The legacy tables above stay so an older
-- group-and-end script cannot replace or read another junction.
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

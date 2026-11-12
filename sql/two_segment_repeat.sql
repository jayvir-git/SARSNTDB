-- Repeat coordinates for the Two-segment page (Jim 2026-11-11 2:43 PM, D-94): Coord 1 / Coord 2 = start of the left /
-- right copy of the repeat at a junction, keyed like two_segment_structure (kind, left, right). Diff 1 and Diff 2 are
-- worked out on the page from these and the deletion. Rows come from scripts/import_two_segment_repeats.py (the data
-- file stays out of git). Reverse with sql/two_segment_repeat_drop.sql.
CREATE TABLE IF NOT EXISTS `two_segment_repeat` (
  `junction_kind` varchar(3) NOT NULL,
  `coord_left` int(10) NOT NULL,
  `coord_right` int(10) NOT NULL,
  `coord1` int(10) NOT NULL,
  `coord2` int(10) NOT NULL,
  `repeat_seq` varchar(255) NOT NULL,
  `source` varchar(128) NOT NULL,
  PRIMARY KEY (`junction_kind`, `coord_left`, `coord_right`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

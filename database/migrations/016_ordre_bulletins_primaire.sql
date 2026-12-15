-- Positions des groupes et enseignements sur un bulletin du primaire.
CREATE TABLE IF NOT EXISTS bulletin_layout_positions (
    class_id BIGINT UNSIGNED NOT NULL,
    item_key VARCHAR(32) NOT NULL,
    position SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (class_id, item_key),
    CONSTRAINT fk_bulletin_layout_class FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS discovery_sources (
    vendor_id BIGINT UNSIGNED NOT NULL,
    url VARCHAR(2048) NOT NULL,
    path VARCHAR(240) NOT NULL DEFAULT '',
    id_field VARCHAR(240) NOT NULL DEFAULT 'id',
    name_field VARCHAR(240) NOT NULL DEFAULT 'name',
    enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
    checked_at DATETIME NULL,
    next_at DATETIME NULL,
    revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
    message VARCHAR(500) NOT NULL DEFAULT '',
    items MEDIUMTEXT NOT NULL,
    PRIMARY KEY (vendor_id),
    KEY discovery_due (enabled, next_at),
    CONSTRAINT discovery_vendor_fk FOREIGN KEY (vendor_id) REFERENCES vendors (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

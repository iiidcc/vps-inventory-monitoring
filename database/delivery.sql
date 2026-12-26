-- Additive MySQL 5.7 migration. Never changes imported subscriptions or prices.
CREATE TABLE IF NOT EXISTS subscription_rules (
    user_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    restock TINYINT UNSIGNED NOT NULL DEFAULT 1,
    price_drop TINYINT UNSIGNED NOT NULL DEFAULT 0,
    period VARCHAR(20) NOT NULL DEFAULT 'yearly',
    threshold DECIMAL(16,4) NULL,
    channels VARCHAR(128) NOT NULL DEFAULT '',
    PRIMARY KEY (user_id, product_id),
    CONSTRAINT delivery_subscription_fk FOREIGN KEY (user_id, product_id)
        REFERENCES subscriptions(user_id, product_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS price_observations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    product_id BIGINT UNSIGNED NOT NULL,
    period VARCHAR(20) NOT NULL,
    currency VARCHAR(12) NOT NULL,
    old_amount DECIMAL(16,4) NULL,
    amount DECIMAL(16,4) NOT NULL,
    history_id BIGINT UNSIGNED NULL,
    series_key CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    KEY product_period (product_id, period, id),
    KEY sample_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The outbox does not contain destinations, secrets, submitted data or bodies.
-- kind selects the source table: restock -> events, price -> price_observations.
CREATE TABLE IF NOT EXISTS delivery_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    product_id BIGINT UNSIGNED NOT NULL,
    kind VARCHAR(16) NOT NULL,
    event_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    channel VARCHAR(24) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'pending',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_at DATETIME NULL,
    reason VARCHAR(150) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY delivery_once (kind, event_id, user_id, channel),
    KEY delivery_due (status, next_at),
    KEY delivery_claim (status, updated_at),
    KEY delivery_product (product_id),
    KEY delivery_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Guest events only. No target, message text, OTP or cancellation URL is stored in this outbox.
CREATE TABLE IF NOT EXISTS guest_delivery_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    product_id BIGINT UNSIGNED NOT NULL,
    subscription_id BIGINT UNSIGNED NOT NULL,
    subscription_updated_at DATETIME(6) NOT NULL,
    revision INT UNSIGNED NOT NULL,
    kind VARCHAR(16) NOT NULL,
    event_id BIGINT UNSIGNED NOT NULL,
    channel VARCHAR(24) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'pending',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_at DATETIME NULL,
    reason VARCHAR(150) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY guest_once (kind, event_id, subscription_id),
    KEY guest_due (status, next_at),
    KEY guest_claim (status, updated_at),
    KEY guest_history (subscription_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

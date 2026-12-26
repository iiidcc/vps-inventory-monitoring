CREATE TABLE IF NOT EXISTS guest_controls (
 id TINYINT UNSIGNED PRIMARY KEY, enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
 channels VARCHAR(160) NOT NULL, revision INT UNSIGNED NOT NULL DEFAULT 1,
 updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS guest_challenges (
 challenge CHAR(32) CHARACTER SET ascii PRIMARY KEY,
 binding CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
 proof CHAR(64) CHARACTER SET ascii NOT NULL, attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 preview TINYINT UNSIGNED NOT NULL, target_ref CHAR(64) CHARACTER SET ascii NOT NULL,
 issued_at DATETIME NOT NULL, dispatch VARCHAR(12) CHARACTER SET ascii NOT NULL,
 code_cipher TEXT NULL, options TEXT NOT NULL, expires_at DATETIME NOT NULL, revision INT UNSIGNED NOT NULL,
 INDEX guest_pending(preview,dispatch,issued_at), INDEX guest_contact(target_ref,issued_at),
 INDEX guest_expires(expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS guest_subscriptions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 product_id BIGINT UNSIGNED NOT NULL,
 channel VARCHAR(24) CHARACTER SET ascii NOT NULL,
 target_ref CHAR(64) CHARACTER SET ascii NULL, mask VARCHAR(120) NOT NULL,
 restock TINYINT UNSIGNED NOT NULL, price_drop TINYINT UNSIGNED NOT NULL,
 period VARCHAR(12) NOT NULL, threshold DECIMAL(16,4) NULL,
 status VARCHAR(16) NOT NULL, preview TINYINT UNSIGNED NOT NULL,
 target_cipher TEXT NULL, cancel_cipher TEXT NULL,
 cancel_digest CHAR(64) CHARACTER SET ascii NULL UNIQUE,
 created_at DATETIME NOT NULL, updated_at DATETIME(6) NOT NULL,
 UNIQUE KEY guest_one (product_id,channel,target_ref),
 KEY guest_status (status,channel,product_id),
 CONSTRAINT guest_product_fk FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_hubspot_deliveries (
    call_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status VARCHAR(24) NOT NULL,
    remote_id VARCHAR(32) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (call_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_hubspot_queue (
    call_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    credential_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload TEXT NOT NULL,
    contact_id VARCHAR(32) DEFAULT NULL,
    call_timestamp VARCHAR(32) NOT NULL,
    due_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    claimed_at DATETIME DEFAULT NULL,
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    rate_limited TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (call_key),
    INDEX idx_due (due_at),
    INDEX idx_rate_limit (credential_hash, rate_limited, due_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

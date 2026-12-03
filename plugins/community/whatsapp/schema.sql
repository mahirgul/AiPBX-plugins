CREATE TABLE IF NOT EXISTS plg_wa_numbers (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    phone_number_id VARCHAR(32) CHARACTER SET ascii NOT NULL UNIQUE,
    display_number VARCHAR(25) NOT NULL,
    waba_id VARCHAR(32) CHARACTER SET ascii NOT NULL DEFAULT '',
    label VARCHAR(100) NOT NULL,
    enabled TINYINT NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_wa_access (
    number_id INT UNSIGNED NOT NULL,
    user_id INT NOT NULL,
    PRIMARY KEY (number_id, user_id),
    KEY user_numbers (user_id, number_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_wa_conversations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    number_id INT UNSIGNED NOT NULL,
    customer_wa_id VARCHAR(25) CHARACTER SET ascii NOT NULL,
    customer_name VARCHAR(160) NOT NULL DEFAULT '',
    status ENUM('unassigned','assigned','closed') NOT NULL DEFAULT 'unassigned',
    assigned_user_id INT DEFAULT NULL,
    claimed_at DATETIME DEFAULT NULL,
    last_customer_msg_at DATETIME DEFAULT NULL,
    last_message_at DATETIME DEFAULT NULL,
    last_preview VARCHAR(240) NOT NULL DEFAULT '',
    unread_count INT UNSIGNED NOT NULL DEFAULT 0,
    revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY number_customer (number_id, customer_wa_id),
    KEY inbox_revision (number_id, revision),
    KEY queue_order (number_id, status, last_message_at),
    KEY owner_state (assigned_user_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_wa_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    conversation_id BIGINT UNSIGNED NOT NULL,
    wa_message_id VARCHAR(240) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL UNIQUE,
    request_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL UNIQUE,
    direction ENUM('in','out') NOT NULL,
    sender_user_id INT DEFAULT NULL,
    msg_type VARCHAR(24) CHARACTER SET ascii NOT NULL,
    body TEXT NOT NULL,
    media_id VARCHAR(32) CHARACTER SET ascii DEFAULT NULL,
    filename VARCHAR(180) NOT NULL DEFAULT '',
    wa_status ENUM('queued','sent','delivered','read','failed') NOT NULL,
    error_detail VARCHAR(150) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revision BIGINT UNSIGNED NOT NULL,
    KEY timeline (conversation_id,id),
    KEY timeline_delta (conversation_id,revision),
    KEY pending_messages (wa_status,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_wa_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    conversation_id BIGINT UNSIGNED NOT NULL,
    actor_user_id INT DEFAULT NULL,
    event_type ENUM('claimed','transferred','released','closed','reopened') NOT NULL,
    target_user_id INT DEFAULT NULL,
    note VARCHAR(500) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revision BIGINT UNSIGNED NOT NULL,
    KEY conversation_events (conversation_id,revision)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_wa_clock (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    revision BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS plg_wa_receipts (
    number_id INT UNSIGNED NOT NULL,
    wa_message_id VARCHAR(240) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    rank_value TINYINT UNSIGNED NOT NULL,
    error_detail VARCHAR(150) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (number_id,wa_message_id),
    KEY stale_receipts (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_wa_templates (
    number_id INT UNSIGNED NOT NULL,
    name VARCHAR(128) CHARACTER SET ascii NOT NULL,
    language VARCHAR(24) CHARACTER SET ascii NOT NULL,
    body TEXT NOT NULL,
    header TEXT NOT NULL,
    PRIMARY KEY (number_id,name,language)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_wa_media (
    message_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    mime VARCHAR(60) CHARACTER SET ascii NOT NULL,
    name VARCHAR(180) NOT NULL,
    data MEDIUMBLOB NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_wa_notices (
    conversation_id BIGINT UNSIGNED NOT NULL,
    user_id INT NOT NULL,
    queued_at DATETIME NOT NULL,
    sent_at DATETIME DEFAULT NULL,
    PRIMARY KEY (conversation_id,user_id),
    KEY pending_notice (sent_at,queued_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

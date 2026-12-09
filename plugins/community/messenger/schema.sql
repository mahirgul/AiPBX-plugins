CREATE TABLE IF NOT EXISTS plg_msg_pages (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    page_id VARCHAR(32) CHARACTER SET ascii NOT NULL UNIQUE,
    page_name VARCHAR(120) NOT NULL DEFAULT '',
    label VARCHAR(100) NOT NULL,
    enabled TINYINT NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_msg_access (
    page_row_id INT UNSIGNED NOT NULL,
    user_id INT NOT NULL,
    PRIMARY KEY (page_row_id, user_id),
    KEY user_pages (user_id, page_row_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_msg_conversations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    page_row_id INT UNSIGNED NOT NULL,
    customer_psid VARCHAR(32) CHARACTER SET ascii NOT NULL,
    customer_name VARCHAR(160) NOT NULL DEFAULT '',
    profile_checked TINYINT NOT NULL DEFAULT 0,
    status ENUM('unassigned','assigned','closed') NOT NULL DEFAULT 'unassigned',
    assigned_user_id INT DEFAULT NULL,
    claimed_at DATETIME DEFAULT NULL,
    last_customer_msg_at DATETIME DEFAULT NULL,
    last_message_at DATETIME DEFAULT NULL,
    delivery_watermark DATETIME DEFAULT NULL,
    read_watermark DATETIME DEFAULT NULL,
    last_preview VARCHAR(240) NOT NULL DEFAULT '',
    unread_count INT UNSIGNED NOT NULL DEFAULT 0,
    revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY page_customer (page_row_id, customer_psid),
    KEY inbox_revision (page_row_id, revision),
    KEY queue_order (page_row_id, status, last_message_at),
    KEY owner_state (assigned_user_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_msg_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    conversation_id BIGINT UNSIGNED NOT NULL,
    msg_message_id VARCHAR(240) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL UNIQUE,
    request_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL UNIQUE,
    direction ENUM('in','out') NOT NULL,
    sender_user_id INT DEFAULT NULL,
    msg_type VARCHAR(24) CHARACTER SET ascii NOT NULL,
    body TEXT NOT NULL,
    media_url VARCHAR(1024) CHARACTER SET ascii DEFAULT NULL,
    media_mime VARCHAR(60) CHARACTER SET ascii NOT NULL DEFAULT '',
    media_data MEDIUMBLOB DEFAULT NULL,
    filename VARCHAR(180) NOT NULL DEFAULT '',
    msg_status ENUM('queued','sent','delivered','read','failed') NOT NULL,
    error_detail VARCHAR(150) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revision BIGINT UNSIGNED NOT NULL,
    KEY timeline (conversation_id,id),
    KEY timeline_delta (conversation_id,revision),
    KEY pending_messages (msg_status,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_msg_events (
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

CREATE TABLE IF NOT EXISTS plg_msg_clock (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    revision BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS plg_msg_notices (
    conversation_id BIGINT UNSIGNED NOT NULL,
    user_id INT NOT NULL,
    queued_at DATETIME NOT NULL,
    sent_at DATETIME DEFAULT NULL,
    PRIMARY KEY (conversation_id,user_id),
    KEY pending_notice (sent_at,queued_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

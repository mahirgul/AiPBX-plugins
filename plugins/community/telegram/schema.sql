CREATE TABLE IF NOT EXISTS plg_tg_agents (
    user_id INT NOT NULL PRIMARY KEY
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS plg_tg_binding (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    bot_id BIGINT UNSIGNED NOT NULL,
    username VARCHAR(64) CHARACTER SET ascii NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    secret_hash CHAR(64) CHARACTER SET ascii NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS plg_tg_threads (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    bot_id BIGINT UNSIGNED NOT NULL,
    chat_id BIGINT UNSIGNED NOT NULL,
    customer_name VARCHAR(160) NOT NULL,
    username VARCHAR(64) CHARACTER SET ascii NOT NULL DEFAULT '',
    status ENUM('queued','assigned','resolved') NOT NULL DEFAULT 'queued',
    owner_id INT DEFAULT NULL,
    preview VARCHAR(240) NOT NULL DEFAULT '',
    last_activity DATETIME DEFAULT NULL,
    revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY bot_chat (bot_id,chat_id),
    KEY bot_delta (bot_id,revision)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_tg_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    thread_id BIGINT UNSIGNED NOT NULL,
    telegram_id BIGINT UNSIGNED DEFAULT NULL,
    request_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL UNIQUE,
    direction ENUM('in','out') NOT NULL,
    sender_user_id INT DEFAULT NULL,
    body TEXT NOT NULL,
    file_id VARCHAR(512) CHARACTER SET ascii DEFAULT NULL,
    file_name VARCHAR(180) NOT NULL DEFAULT '',
    state ENUM('received','sending','sent','failed') NOT NULL,
    error_message VARCHAR(180) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    revision BIGINT UNSIGNED NOT NULL,
    UNIQUE KEY telegram_message (thread_id,direction,telegram_id),
    KEY thread_delta (thread_id,revision),
    KEY stuck_send (state,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_tg_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    thread_id BIGINT UNSIGNED NOT NULL,
    actor_id INT DEFAULT NULL,
    target_id INT DEFAULT NULL,
    action ENUM('claimed','transferred','released','resolved','reopened') NOT NULL,
    note VARCHAR(500) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    revision BIGINT UNSIGNED NOT NULL,
    KEY thread_delta (thread_id,revision)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_tg_clock (
    id TINYINT NOT NULL PRIMARY KEY,
    revision BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS plg_tg_media (
    message_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    mime VARCHAR(60) CHARACTER SET ascii NOT NULL,
    name VARCHAR(180) NOT NULL,
    data MEDIUMBLOB NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_tg_notices (
    thread_id BIGINT UNSIGNED NOT NULL,
    user_id INT NOT NULL,
    queued_at DATETIME NOT NULL,
    notified_at DATETIME DEFAULT NULL,
    PRIMARY KEY (thread_id,user_id),
    KEY notice_queue (notified_at,queued_at)
) ENGINE=InnoDB;

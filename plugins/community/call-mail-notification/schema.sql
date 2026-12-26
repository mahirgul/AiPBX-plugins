CREATE TABLE IF NOT EXISTS plg_call_mail_calls (
  linkedid VARCHAR(100) NOT NULL PRIMARY KEY,
  data_json MEDIUMTEXT NOT NULL,
  extensions_json TEXT NOT NULL,
  completed TINYINT(1) NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY ix_calls_cleanup (completed, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_call_mail_queue (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  dedup_key CHAR(64) NOT NULL,
  recipient VARCHAR(254) NOT NULL,
  sender VARCHAR(254) NOT NULL,
  subject VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  state VARCHAR(20) NOT NULL DEFAULT 'pending',
  attempts INT NOT NULL DEFAULT 0,
  next_attempt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  last_error VARCHAR(500) NULL,
  UNIQUE KEY uq_dedup (dedup_key),
  KEY ix_due (state, next_attempt),
  KEY ix_queue_cleanup (state, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS plg_visual_ivr_flows (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(255) NOT NULL DEFAULT '',
    internal_number VARCHAR(10) DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    draft_json LONGTEXT NOT NULL,
    published_version_id INT DEFAULT NULL,
    published_version_num INT NOT NULL DEFAULT 0,
    created_by INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_plg_vivr_intnum (internal_number),
    KEY idx_plg_vivr_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plg_visual_ivr_versions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    flow_id INT NOT NULL,
    version_num INT NOT NULL,
    note VARCHAR(255) NOT NULL DEFAULT '',
    flow_json LONGTEXT NOT NULL,
    dialplan_hash VARCHAR(64) NOT NULL DEFAULT '',
    published_by INT DEFAULT NULL,
    published_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_plg_vivr_flow_ver (flow_id, version_num),
    KEY idx_plg_vivr_ver_flow (flow_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plg_visual_ivr_secrets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NOT NULL DEFAULT '',
    value_enc TEXT NOT NULL,
    created_by INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_plg_vivr_secret_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

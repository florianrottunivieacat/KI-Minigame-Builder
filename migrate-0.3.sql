-- Nur für bestehende Installationen (0.1/0.2). Neue Installationen nutzen schema.sql.
ALTER TABLE sessions ADD COLUMN endpoint VARCHAR(60) NULL AFTER nickname;
ALTER TABLE messages ADD COLUMN endpoint VARCHAR(60) NULL AFTER finish_reason;

ALTER TABLE messages ADD COLUMN started_at DATETIME NULL AFTER endpoint;

CREATE TABLE endpoint_state (
  name VARCHAR(60) PRIMARY KEY,
  failures INT UNSIGNED NOT NULL DEFAULT 0,
  paused_until DATETIME NULL,
  last_ok_at DATETIME NULL,
  last_error VARCHAR(500) NULL,
  last_error_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 0.5: Tailored AI
CREATE TABLE IF NOT EXISTS workshop_ai (
  workshop_id INT UNSIGNED NOT NULL, endpoint VARCHAR(60) NOT NULL, tai_id VARCHAR(64) NULL,
  prompt_hash CHAR(64) NOT NULL DEFAULT '', last_error VARCHAR(500) NULL, synced_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (workshop_id, endpoint), FOREIGN KEY (workshop_id) REFERENCES workshops(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

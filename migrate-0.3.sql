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

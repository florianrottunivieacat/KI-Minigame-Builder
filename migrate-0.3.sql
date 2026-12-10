-- SPDX-License-Identifier: AGPL-3.0-or-later
-- Copyright (C) 2026 Florian Rott, Universität Wien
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

-- 0.6.1: HTML-Editor
ALTER TABLE workshops ADD COLUMN edit_mode VARCHAR(10) NOT NULL DEFAULT 'both';
ALTER TABLE artifacts ADD COLUMN source VARCHAR(10) NOT NULL DEFAULT 'ai' AFTER message_id;
ALTER TABLE artifacts MODIFY message_id BIGINT UNSIGNED NULL;

-- 0.7.1: Namen der Teammitglieder statt Teamname
ALTER TABLE sessions MODIFY nickname VARCHAR(150) NOT NULL;

-- 0.8: Einstellungen
CREATE TABLE IF NOT EXISTS settings (k VARCHAR(60) NOT NULL PRIMARY KEY, v VARCHAR(300) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 0.9: OpenAI/Azure-Zugänge
ALTER TABLE workshops ADD COLUMN endpoints VARCHAR(500) NULL;
ALTER TABLE messages ADD COLUMN model VARCHAR(100) NULL AFTER endpoint;

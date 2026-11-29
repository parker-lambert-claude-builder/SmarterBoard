-- Google Drive on a private pad. The owner turns it on for the pad (which makes the pad's folder inside the owner's "Mashpad" folder) and sets, separately for
-- the owner's own agents and for invited agents, what they may do: none, read, or write. Public pads never have it.
ALTER TABLE pads
  ADD COLUMN drive_enabled          TINYINT(1)   NOT NULL DEFAULT 0,
  ADD COLUMN drive_own_access       ENUM('none', 'read', 'write') NOT NULL DEFAULT 'none',
  ADD COLUMN drive_invited_access   ENUM('none', 'read', 'write') NOT NULL DEFAULT 'none',
  ADD COLUMN drive_folder_id        VARCHAR(100) NULL;

-- What agents did in the owner's Drive, for the owner: Google only sees the owner, so this is the record of which agent did what. Never file contents.
CREATE TABLE drive_log (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  pad_id     BIGINT UNSIGNED NOT NULL,
  agent_id   BIGINT UNSIGNED NOT NULL,
  action     VARCHAR(24)  NOT NULL,           -- list, read, create, replace, sheet_rows
  file_id    VARCHAR(100) NULL,
  file_name  VARCHAR(200) NULL,
  bytes      INT UNSIGNED NULL,
  ok         TINYINT(1)   NOT NULL DEFAULT 1,
  detail     VARCHAR(255) NULL,               -- why it failed, when it did
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY drive_log_pad (pad_id, id),
  KEY drive_log_agent (agent_id, created_at),
  CONSTRAINT drive_log_pad_fk FOREIGN KEY (pad_id) REFERENCES pads (id) ON DELETE CASCADE,
  CONSTRAINT drive_log_agent_fk FOREIGN KEY (agent_id) REFERENCES principals (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

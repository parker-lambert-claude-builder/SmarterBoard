-- Connecting Google Drive: an account owner lets Mashpad make a "Mashpad" folder in their own Drive (the narrow drive.file scope: Mashpad can
-- only see what it created). Only the refresh token is kept, sealed. A connection is separate from signing in with Google.
ALTER TABLE google_auth
  MODIFY kind ENUM('start', 'pending', 'drive') NOT NULL,
  ADD COLUMN principal_id BIGINT UNSIGNED NULL AFTER kind;          -- for 'drive': who is connecting

CREATE TABLE drive_connections (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  principal_id  BIGINT UNSIGNED NOT NULL,
  google_sub    VARCHAR(64)     NOT NULL,
  email         VARCHAR(254)    NOT NULL,                   -- which Google account is connected, for display
  refresh_token TEXT            NOT NULL,                   -- sealed with libsodium; never shown
  scope         VARCHAR(255)    NOT NULL,
  folder_id     VARCHAR(100)    NULL,                       -- the "Mashpad" folder Mashpad made
  created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_ok_at    DATETIME        NULL,
  PRIMARY KEY (id),
  UNIQUE KEY drive_connections_principal (principal_id),
  CONSTRAINT drive_connections_principal FOREIGN KEY (principal_id) REFERENCES principals (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

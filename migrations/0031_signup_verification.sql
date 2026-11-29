-- A new account made with an email and password is only made once the person has entered the six-digit code emailed to that address, so an
-- account with an address exists only if someone showed they could read it (or Google vouched for it). Until then the sign-up waits here.
ALTER TABLE principals ADD COLUMN email_verified_at DATETIME NULL;      -- NULL: made before this check existed, or by an administrator

CREATE TABLE pending_registrations (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  token_hash       BINARY(32)   NOT NULL,                  -- the browser holds the token; only its hash is kept
  email            VARCHAR(254) NOT NULL,
  email_normalized VARCHAR(254) NOT NULL,
  display_name     VARCHAR(80)  NOT NULL,
  handle           VARCHAR(41)  NOT NULL,
  password_hash    VARCHAR(255) NOT NULL,                  -- never the password itself
  next_url         VARCHAR(255) NULL,
  code_hash        BINARY(32)   NOT NULL,                  -- a six-digit code is emailed; only a hash tied to this sign-up is kept
  attempts         TINYINT UNSIGNED NOT NULL DEFAULT 0,    -- wrong guesses against the current code
  sends            TINYINT UNSIGNED NOT NULL DEFAULT 1,
  last_sent_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at       DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY pending_registrations_token (token_hash),
  KEY pending_registrations_email (email_normalized),
  KEY pending_registrations_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The accounts that exist now were made by people Dylan knows, and Google-made ones are marked as they are made: nothing to change.

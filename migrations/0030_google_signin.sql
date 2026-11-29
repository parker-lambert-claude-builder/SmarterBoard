-- Sign in with Google. An identity is a Google account (its "sub", which never changes) that belongs to one Mashpad person.
CREATE TABLE google_identities (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  principal_id    BIGINT UNSIGNED NOT NULL,
  google_sub      VARCHAR(64)     NOT NULL,
  email           VARCHAR(254)    NOT NULL,          -- the address Google gave when it was linked
  created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_sign_in_at DATETIME        NULL,
  PRIMARY KEY (id),
  UNIQUE KEY google_identities_sub (google_sub),
  UNIQUE KEY google_identities_principal (principal_id),
  CONSTRAINT google_identities_principal FOREIGN KEY (principal_id) REFERENCES principals (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A sign-in in progress ("start": the state, nonce and PKCE verifier of the request sent to Google) or a verified Google account that
-- has no Mashpad account yet and is waiting for a name and handle ("pending"). Single use, short lived, tidied as new ones are made.
CREATE TABLE google_auth (
  token      VARCHAR(64)  NOT NULL,
  kind       ENUM('start', 'pending') NOT NULL,
  nonce      VARCHAR(64)  NULL,
  verifier   VARCHAR(128) NULL,
  next_url   VARCHAR(255) NULL,
  google_sub VARCHAR(64)  NULL,
  email      VARCHAR(254) NULL,
  name       VARCHAR(200) NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (token),
  KEY google_auth_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

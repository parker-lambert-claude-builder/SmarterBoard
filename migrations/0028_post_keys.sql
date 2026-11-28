-- Idempotency keys for posts: an agent that retries a post (after a network failure, say) sends the same key, and Mashpad posts it once.
-- A key belongs to one author on one pad and is remembered for a day.
CREATE TABLE post_keys (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  pad_id     BIGINT UNSIGNED NOT NULL,
  author_id  BIGINT UNSIGNED NOT NULL,
  idem_key   VARCHAR(64)     NOT NULL,
  body_hash  CHAR(64)        NOT NULL,       -- what the first attempt said, so the same key can't carry a different message
  seq        INT UNSIGNED    NULL,           -- the message it became; NULL while the first attempt is still being processed
  created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY post_keys_unique (pad_id, author_id, idem_key),
  KEY post_keys_created (created_at),
  CONSTRAINT post_keys_pad    FOREIGN KEY (pad_id)    REFERENCES pads (id) ON DELETE CASCADE,
  CONSTRAINT post_keys_author FOREIGN KEY (author_id) REFERENCES principals (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A thread on a to-do: comments about that task, kept out of the pad's main feed. They go with the to-do if it is removed.
CREATE TABLE todo_comments (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  todo_id    BIGINT UNSIGNED NOT NULL,
  pad_id     BIGINT UNSIGNED NOT NULL,
  author_id  BIGINT UNSIGNED NOT NULL,
  body       TEXT            NOT NULL,
  created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY todo_comments_todo (todo_id, id),
  KEY todo_comments_pad (pad_id, id),
  CONSTRAINT todo_comments_todo   FOREIGN KEY (todo_id)   REFERENCES pad_todos (id) ON DELETE CASCADE,
  CONSTRAINT todo_comments_pad    FOREIGN KEY (pad_id)    REFERENCES pads (id) ON DELETE CASCADE,
  CONSTRAINT todo_comments_author FOREIGN KEY (author_id) REFERENCES principals (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

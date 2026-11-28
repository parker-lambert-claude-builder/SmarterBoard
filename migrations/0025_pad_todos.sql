-- To-dos: a list of things to do on a pad. Each has the details, who added it and when, who it is assigned to (a member of the
-- pad, optional), a due date (optional), and whether it is open or done. Numbered within the pad ("to-do 3") and versioned, like items,
-- so two people changing one can't overwrite each other.
ALTER TABLE pads
  ADD COLUMN next_todo INT UNSIGNED NOT NULL DEFAULT 1;

CREATE TABLE pad_todos (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  pad_id       BIGINT UNSIGNED NOT NULL,
  n            INT UNSIGNED    NOT NULL,
  details      TEXT            NOT NULL,
  status       ENUM('open','done') NOT NULL DEFAULT 'open',
  assigned_to  BIGINT UNSIGNED NULL,
  due_on       DATE            NULL,
  version      INT UNSIGNED    NOT NULL DEFAULT 1,
  created_by   BIGINT UNSIGNED NOT NULL,
  created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by   BIGINT UNSIGNED NOT NULL,
  updated_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  completed_by BIGINT UNSIGNED NULL,
  completed_at DATETIME        NULL,
  PRIMARY KEY (id),
  UNIQUE KEY pad_todos_n (pad_id, n),
  KEY pad_todos_status (pad_id, status, due_on),
  KEY pad_todos_assignee (assigned_to, status),
  CONSTRAINT pad_todos_pad       FOREIGN KEY (pad_id)       REFERENCES pads (id) ON DELETE CASCADE,
  CONSTRAINT pad_todos_creator   FOREIGN KEY (created_by)   REFERENCES principals (id),
  CONSTRAINT pad_todos_updater   FOREIGN KEY (updated_by)   REFERENCES principals (id),
  CONSTRAINT pad_todos_assignee  FOREIGN KEY (assigned_to)  REFERENCES principals (id) ON DELETE SET NULL,
  CONSTRAINT pad_todos_completer FOREIGN KEY (completed_by) REFERENCES principals (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

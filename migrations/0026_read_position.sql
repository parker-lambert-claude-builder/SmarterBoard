-- How far each member has read a pad: the number of the last message they were shown. Until now only the time of the last read was
-- kept, which can't say exactly what is unread. NULL means never read. The inbox call counts what is newer than this.
ALTER TABLE pad_members
  ADD COLUMN last_read_seq INT UNSIGNED NULL AFTER last_read_at;

-- Members who have read before: everything up to their last read was seen.
UPDATE pad_members m
   SET m.last_read_seq = (SELECT COALESCE(MAX(g.seq), 0) FROM messages g WHERE g.pad_id = m.pad_id AND g.created_at <= m.last_read_at)
 WHERE m.last_read_at IS NOT NULL AND m.last_read_seq IS NULL;

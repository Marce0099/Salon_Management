-- Cash sessions may span midnight and several can exist per calendar day (one open at a time).
-- Sales/outcomes belong to a session by time window [open_date_time, close_date_time].
ALTER TABLE cash DROP INDEX uniq_open_date;
ALTER TABLE cash DROP COLUMN open_date;
ALTER TABLE cash ADD INDEX idx_cash_close (close_date_time);

-- Legacy rows left unclosed on earlier days (the old rule ignored them): close each one when the next
-- session opened, so only the newest can remain open and windows never overlap. No closing snapshot is invented.
UPDATE cash c
JOIN (SELECT c1.id_cash, (SELECT MIN(c2.open_date_time) FROM cash c2 WHERE c2.id_cash > c1.id_cash) AS nxt
      FROM cash c1 WHERE c1.close_date_time IS NULL) x ON x.id_cash = c.id_cash
SET c.close_date_time = x.nxt
WHERE x.nxt IS NOT NULL;

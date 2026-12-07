-- Idempotent "Enviar a cocina": a retried request (lost response on flaky Wi-Fi) returns the order it already created instead of making a second one.
-- request_key = md5(per-screen random id | tab | bill | exact items payload), NULL for orders created before this migration / by other paths.
ALTER TABLE orders_kitchen ADD COLUMN request_key CHAR(32) NULL AFTER id_admin;
ALTER TABLE orders_kitchen ADD UNIQUE KEY uq_orders_request_key (request_key);

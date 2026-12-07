-- Per-product kitchen printer (S4): a product can send its comanda line to its own kitchen printer (e.g. a beer -> bar),
-- overriding its menu category's printer. Routing: product printer (if an active kitchen printer) > category printer > default kitchen printer.
ALTER TABLE products ADD COLUMN id_printer INT(11) NULL DEFAULT NULL AFTER prints_kitchen,
  ADD KEY idx_products_printer (id_printer),
  ADD CONSTRAINT fk_products_printer FOREIGN KEY (id_printer) REFERENCES printers (id_printer) ON DELETE SET NULL;

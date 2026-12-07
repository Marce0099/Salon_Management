-- Selling packs (S4 A5): a product can be a BUNDLE of another one, e.g. "Six-pack Tona" = 6 x "Tona". It has its own name/price/barcode
-- but no stock of its own: selling it takes bundle_units units of bundle_of (the base, a stocked non-bundle product). NULL = normal product.
ALTER TABLE products ADD COLUMN bundle_of INT(3) UNSIGNED ZEROFILL NULL DEFAULT NULL AFTER is_service,
  ADD COLUMN bundle_units SMALLINT UNSIGNED NULL DEFAULT NULL AFTER bundle_of,
  ADD KEY idx_products_bundle_of (bundle_of),
  ADD CONSTRAINT fk_products_bundle_of FOREIGN KEY (bundle_of) REFERENCES products (id_product) ON DELETE SET NULL;
-- Where an order line's product stock really came from, snapshotted at send: product id + units per line unit (bundle = base x N,
-- plain stocked product = itself x 1, dish = NULL). A void restocks exactly qty x stock_mult into stock_product. NULL on lines sent
-- before this migration = old rule (the line's own product, x 1).
ALTER TABLE order_items ADD COLUMN stock_product INT(11) NULL DEFAULT NULL AFTER stock_snapshot,
  ADD COLUMN stock_mult SMALLINT UNSIGNED NULL DEFAULT NULL AFTER stock_product;

-- Per-product detail of equal-split shares (S4). A share of an equal split is sold as ONE line of the placeholder product
-- SPLIT-CONSUMO, so reports by category/product could not count it. sale_split_lines is the snapshot, written at checkout,
-- of which products that share line paid for: quantity = units of the parent bill's products x the share's fraction
-- (share amount / sum of all shares, both fixed at split time; 4 decimals; the positionally last share takes the remainder), amount = the share line's C$ (after its discount) apportioned
-- by product value, largest remainder to the cent, so the rows of one share line add up to that line exactly.
-- A snapshot (not computed at report time) because an admin may still void lines of a paid bill later.
CREATE TABLE sale_split_lines (
  id_split_line INT(11) NOT NULL AUTO_INCREMENT,
  id_sale INT(3) UNSIGNED ZEROFILL NOT NULL,
  id_sale_product INT(11) NOT NULL,
  id_bill INT(11) NULL DEFAULT NULL COMMENT 'parent (split) bill',
  id_product INT(3) UNSIGNED ZEROFILL NOT NULL,
  product_name VARCHAR(255) NOT NULL DEFAULT '',
  quantity DECIMAL(12,4) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  PRIMARY KEY (id_split_line),
  KEY idx_ssl_sale (id_sale),
  KEY idx_ssl_product (id_product),
  UNIQUE KEY uq_ssl_line_product (id_sale_product, id_product),
  CONSTRAINT fk_ssl_sale FOREIGN KEY (id_sale) REFERENCES sales (id_sale) ON DELETE CASCADE,
  CONSTRAINT fk_ssl_sale_product FOREIGN KEY (id_sale_product) REFERENCES sale_products (id_sale_product) ON DELETE CASCADE,
  CONSTRAINT fk_ssl_product FOREIGN KEY (id_product) REFERENCES products (id_product) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

-- Backfill of share sales paid before this migration, from the parent bill's active lines as they are now
-- (proportional, 2-decimal rounding; the cents left over go to the largest row of each share line).
INSERT INTO sale_split_lines (id_sale, id_sale_product, id_bill, id_product, product_name, quantity, amount)
SELECT sp.id_sale, sp.id_sale_product, pb.id_bill, g.id_product, g.name,
  ROUND(g.q * cb.amount_override / ks.ksum, 4),
  ROUND(g.amt * ROUND(sp.quantity * sp.price * (1 - IFNULL(sp.discount, 0) / 100), 2) / pt.psub, 2)
FROM sale_products sp
JOIN products ph ON ph.id_product = sp.id_product AND ph.barcode = 'SPLIT-CONSUMO'
JOIN sales s ON s.id_sale = sp.id_sale
JOIN bills cb ON cb.id_bill = s.id_bill AND cb.parent_bill IS NOT NULL
JOIN bills pb ON pb.id_bill = cb.parent_bill
JOIN (SELECT parent_bill, SUM(amount_override) AS ksum FROM bills WHERE parent_bill IS NOT NULL GROUP BY parent_bill) ks ON ks.parent_bill = pb.id_bill AND ks.ksum > 0
JOIN (SELECT id_bill, SUM(quantity * unit_price) AS psub FROM order_items WHERE status = 'active' GROUP BY id_bill) pt ON pt.id_bill = pb.id_bill AND pt.psub > 0
JOIN (SELECT id_bill, id_product, MIN(product_name) AS name, SUM(quantity) AS q, SUM(quantity * unit_price) AS amt
      FROM order_items WHERE status = 'active' GROUP BY id_bill, id_product) g ON g.id_bill = pb.id_bill
WHERE NOT EXISTS (SELECT 1 FROM sale_split_lines x WHERE x.id_sale_product = sp.id_sale_product);

UPDATE sale_split_lines l
JOIN (SELECT d.id_sale_product, d.diff,
        (SELECT l2.id_split_line FROM sale_split_lines l2 WHERE l2.id_sale_product = d.id_sale_product ORDER BY l2.amount DESC, l2.id_split_line LIMIT 1) AS id_fix
      FROM (SELECT x.id_sale_product, ROUND(sp.quantity * sp.price * (1 - IFNULL(sp.discount, 0) / 100), 2) - SUM(x.amount) AS diff
            FROM sale_split_lines x JOIN sale_products sp ON sp.id_sale_product = x.id_sale_product
            GROUP BY x.id_sale_product, sp.quantity, sp.price, sp.discount) d
      WHERE d.diff <> 0) f ON f.id_fix = l.id_split_line
SET l.amount = l.amount + f.diff;

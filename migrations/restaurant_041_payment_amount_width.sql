-- sale_payments amounts were DECIMAL(7,2): MariaDB (non-strict) silently clamped anything above 99,999.99 (large tab, or dollars/cordobas tendered).
-- Widened to DECIMAL(12,2), same as sales/sale_products money. Values are unchanged.
ALTER TABLE sale_payments
  MODIFY cordoba DECIMAL(12,2) DEFAULT NULL,
  MODIFY dolar DECIMAL(12,2) DEFAULT NULL,
  MODIFY change_cordoba_given DECIMAL(12,2) DEFAULT NULL,
  MODIFY change_dollar_given DECIMAL(12,2) DEFAULT NULL,
  MODIFY change_rounding_cordoba DECIMAL(12,2) DEFAULT NULL;
-- Monthly sales goal (C$) was DECIMAL(8,2): capped at 999,999.99.
ALTER TABLE goals MODIFY amount DECIMAL(12,2) NOT NULL;

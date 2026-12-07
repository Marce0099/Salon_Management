-- Waiter account link: a mesero (employees) may be tied to ONE login (admins) so that account sees its own tips at /my_tips.
-- NULL = not linked. UNIQUE = one account per mesero and one mesero per account. Deactivating the mesero clears the link (app).
ALTER TABLE employees ADD COLUMN id_admin INT(11) NULL DEFAULT NULL AFTER active;
ALTER TABLE employees ADD UNIQUE KEY uq_employees_admin (id_admin);
ALTER TABLE employees ADD CONSTRAINT fk_employees_admin FOREIGN KEY (id_admin) REFERENCES admins (id_admin) ON DELETE SET NULL;

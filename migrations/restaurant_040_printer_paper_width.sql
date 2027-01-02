-- Paper width per printer (S1, real hardware): characters per line of Font A. 32 = 58 mm paper, 42 = 80 mm, 48 = 80 mm wide print area.
-- Every ticket (comanda, void slip, receipt, test page, logo) is rendered for the width of the printer it goes to.
ALTER TABLE printers ADD COLUMN paper_cols TINYINT(3) UNSIGNED NOT NULL DEFAULT 42 AFTER port;

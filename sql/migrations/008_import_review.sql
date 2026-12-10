ALTER TABLE website_import_failures
  ADD COLUMN reviewed_at DATETIME NULL,
  ADD INDEX (reviewed_at,id);

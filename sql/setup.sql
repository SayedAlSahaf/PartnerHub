CREATE DATABASE taskmate CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE taskmate;
SOURCE sql/schema.sql;
SOURCE sql/v1.sql;

SOURCE sql/inventory.sql;
SOURCE sql/orders.sql;
SOURCE sql/migrations/001_order_stock_timing.sql;
SOURCE sql/migrations/002_staff_access.sql;
SOURCE sql/migrations/003_integration_history.sql;
SOURCE sql/migrations/004_order_service.sql;
SOURCE sql/migrations/005_storefront_delivery.sql;
SOURCE sql/migrations/006_telegram_finance.sql;
SOURCE sql/migrations/007_cod_review.sql;
SOURCE sql/migrations/008_import_review.sql;
SOURCE sql/migrations/009_office.sql;

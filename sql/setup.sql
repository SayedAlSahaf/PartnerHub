CREATE DATABASE IF NOT EXISTS partnerhub CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE partnerhub;
SOURCE sql/schema.sql;
SOURCE sql/v1.sql;

SOURCE sql/inventory.sql;
SOURCE sql/orders.sql;

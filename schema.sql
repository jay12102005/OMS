-- Order Management System — database schema (multi-stall)
CREATE DATABASE IF NOT EXISTS order_management CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE order_management;

-- A stall belongs to a type: 'food' (orders, sellers, cash collection) or 'book' (stock orders + cash collection only)
CREATE TABLE IF NOT EXISTS stalls (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(100) NOT NULL,
  type       ENUM('food','book') NOT NULL DEFAULT 'food',
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Roles: super_admin, stall_admin, user (order taker), seller, cash (cash collection), stock (stock manager)
CREATE TABLE IF NOT EXISTS users (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(100) NOT NULL,
  username   VARCHAR(50)  NOT NULL UNIQUE,
  password   VARCHAR(255) NOT NULL,
  pw_plain   VARCHAR(40) NULL COMMENT 'current password shown to admins; only for roles whose password is reset nightly (user, seller, stock)',
  pw_locked  TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = password is never changed by the daily reset',
  role       ENUM('super_admin','stall_admin','user','seller','cash','stock') NOT NULL DEFAULT 'user',
  stall_id   INT UNSIGNED NULL,
  pay_perm   ENUM('cash','online','both') NOT NULL DEFAULT 'both' COMMENT 'which payment types an order taker (role user) may take',
  counter    TINYINT UNSIGNED NULL COMMENT 'counter number (1-20) of a seller',
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_stall (stall_id),
  CONSTRAINT fk_users_stall FOREIGN KEY (stall_id) REFERENCES stalls(id)
) ENGINE=InnoDB;

-- Items are shared by all stalls. stall_id is NULL for them. An item created by a stall admin only for stock orders
-- (stock_only = 1) belongs to that one stall. The stock of an item is kept per stall in stall_items.
CREATE TABLE IF NOT EXISTS items (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stall_id   INT UNSIGNED NULL COMMENT 'only for stock_only items: the stall that created it',
  name       VARCHAR(150) NOT NULL,
  price      DECIMAL(10,2) NOT NULL DEFAULT 0,
  weight     DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'grams',
  pack_charge DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'packaging charge per packet; 0 = item has no packaging option',
  stock_only TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = added by a stall admin for stock orders only; never shown to users or sellers',
  warehouse_stock INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'central stock added by the stock manager; stock orders are limited to it',
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_stall (stall_id),
  CONSTRAINT fk_items_stall FOREIGN KEY (stall_id) REFERENCES stalls(id)
) ENGINE=InnoDB;

-- Stock of an item inside one stall (packets). A stall sells an item only while one of its sellers is assigned to it.
CREATE TABLE IF NOT EXISTS stall_items (
  item_id  INT UNSIGNED NOT NULL,
  stall_id INT UNSIGNED NOT NULL,
  stock    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'packets available',
  PRIMARY KEY (item_id, stall_id),
  KEY idx_stall (stall_id),
  CONSTRAINT fk_si_item  FOREIGN KEY (item_id)  REFERENCES items(id) ON DELETE CASCADE,
  CONSTRAINT fk_si_stall FOREIGN KEY (stall_id) REFERENCES stalls(id)
) ENGINE=InnoDB;

-- Which sellers get which items (a seller only sees orders that contain his items)
CREATE TABLE IF NOT EXISTS item_sellers (
  item_id   INT UNSIGNED NOT NULL,
  seller_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (item_id, seller_id),
  KEY idx_seller (seller_id),
  CONSTRAINT fk_is_item   FOREIGN KEY (item_id)   REFERENCES items(id) ON DELETE CASCADE,
  CONSTRAINT fk_is_seller FOREIGN KEY (seller_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- order_code is case-sensitive (utf8mb4_bin), so "Ab3dE9" and "ab3de9" are different orders.
-- The QR image is never saved; only this 6-character code is stored.
CREATE TABLE IF NOT EXISTS orders (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_code     CHAR(6) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  stall_id       INT UNSIGNED NOT NULL,
  user_id        INT UNSIGNED NOT NULL COMMENT 'the order taker (role user)',
  payment_method ENUM('online','cash') NOT NULL,
  total_qty      INT UNSIGNED NOT NULL,
  total_weight   DECIMAL(12,2) NOT NULL,
  total_amount   DECIMAL(12,2) NOT NULL,
  refund_total   DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT 'money already refunded on this order',
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_order_code (order_code),
  KEY idx_user (user_id),
  KEY idx_stall (stall_id, created_at),
  KEY idx_created (created_at),
  CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_orders_stall FOREIGN KEY (stall_id) REFERENCES stalls(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS order_items (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id      INT UNSIGNED NOT NULL,
  item_id       INT UNSIGNED NULL,
  item_name     VARCHAR(150) NOT NULL,
  price         DECIMAL(10,2) NOT NULL,
  weight        DECIMAL(10,2) NOT NULL,
  qty           INT UNSIGNED NOT NULL,
  delivered_qty INT UNSIGNED NOT NULL DEFAULT 0,
  pack_charge   DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'packaging charge per packet already included in price (0 = no packaging)',
  is_open       TINYINT(1) AS (delivered_qty < qty) STORED COMMENT 'calculated: 1 while some packets are still not delivered (speeds up the seller list)',
  KEY idx_order (order_id),
  KEY idx_open_item (is_open, item_id, order_id),
  CONSTRAINT fk_oi_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS deliveries (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_item_id INT UNSIGNED NOT NULL,
  qty           INT UNSIGNED NOT NULL,
  delivered_by  INT UNSIGNED NOT NULL,
  delivered_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_item (order_item_id),
  KEY idx_delivered (delivered_at),
  CONSTRAINT fk_del_item FOREIGN KEY (order_item_id) REFERENCES order_items(id) ON DELETE CASCADE,
  CONSTRAINT fk_del_user FOREIGN KEY (delivered_by) REFERENCES users(id)
) ENGINE=InnoDB;


-- Stock orders: a stall admin asks for more stock, the stock manager dispatches it (stock of the stall's item increases)
CREATE TABLE IF NOT EXISTS stock_orders (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stall_id      INT UNSIGNED NOT NULL,
  created_by    INT UNSIGNED NOT NULL,
  status        ENUM('pending','dispatched') NOT NULL DEFAULT 'pending',
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  dispatched_by INT UNSIGNED NULL,
  dispatched_at TIMESTAMP NULL,
  KEY idx_status (status, created_at),
  KEY idx_stall (stall_id),
  CONSTRAINT fk_so_stall FOREIGN KEY (stall_id) REFERENCES stalls(id),
  CONSTRAINT fk_so_user  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS stock_order_items (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stock_order_id INT UNSIGNED NOT NULL,
  item_id        INT UNSIGNED NOT NULL,
  item_name      VARCHAR(150) NOT NULL,
  qty            INT UNSIGNED NOT NULL,
  KEY idx_so (stock_order_id),
  CONSTRAINT fk_soi_so   FOREIGN KEY (stock_order_id) REFERENCES stock_orders(id) ON DELETE CASCADE,
  CONSTRAINT fk_soi_item FOREIGN KEY (item_id) REFERENCES items(id)
) ENGINE=InnoDB;

-- Cash collection: one row per stall + business day + round (1..3) + category; the notes are counts of each denomination.
-- Rows are never edited after submit.
CREATE TABLE IF NOT EXISTS cash_entries (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stall_id     INT UNSIGNED NOT NULL,
  entry_date   DATE NOT NULL,
  round_no     TINYINT UNSIGNED NOT NULL,
  category     VARCHAR(20) NOT NULL,
  n500 INT UNSIGNED NOT NULL DEFAULT 0, n200 INT UNSIGNED NOT NULL DEFAULT 0, n100 INT UNSIGNED NOT NULL DEFAULT 0,
  n50  INT UNSIGNED NOT NULL DEFAULT 0, n20  INT UNSIGNED NOT NULL DEFAULT 0, n10  INT UNSIGNED NOT NULL DEFAULT 0,
  n5   INT UNSIGNED NOT NULL DEFAULT 0, n2   INT UNSIGNED NOT NULL DEFAULT 0, n1   INT UNSIGNED NOT NULL DEFAULT 0,
  coin         DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'coins amount',
  total        DECIMAL(12,2) NOT NULL DEFAULT 0,
  submitted_by INT UNSIGNED NOT NULL,
  submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_entry (stall_id, entry_date, round_no, category),
  CONSTRAINT fk_ce_stall FOREIGN KEY (stall_id) REFERENCES stalls(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS cash_days (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stall_id     INT UNSIGNED NOT NULL,
  entry_date   DATE NOT NULL,
  submitted_by INT UNSIGNED NOT NULL,
  submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_day (stall_id, entry_date),
  CONSTRAINT fk_cd_stall FOREIGN KEY (stall_id) REFERENCES stalls(id)
) ENGINE=InnoDB;

-- Online collection: one row per amount that the cash collection person adds for a stall and a date (no time limit).
-- Rows are never edited after submit; several rows for the same stall + date are added together in the reports.
CREATE TABLE IF NOT EXISTS online_collections (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stall_id     INT UNSIGNED NOT NULL,
  entry_date   DATE NOT NULL,
  amount       DECIMAL(12,2) NOT NULL,
  submitted_by INT UNSIGNED NOT NULL,
  submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_stall_date (stall_id, entry_date),
  CONSTRAINT fk_oc_stall FOREIGN KEY (stall_id) REFERENCES stalls(id)
) ENGINE=InnoDB;


-- Money collected from order takers (users) by the stall admin: notes, coins and online amount
CREATE TABLE IF NOT EXISTS user_collections (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stall_id     INT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NOT NULL COMMENT 'the order taker the money was collected from',
  entry_date   DATE NOT NULL COMMENT 'business date of the collection',
  n500 INT UNSIGNED NOT NULL DEFAULT 0, n200 INT UNSIGNED NOT NULL DEFAULT 0, n100 INT UNSIGNED NOT NULL DEFAULT 0,
  n50  INT UNSIGNED NOT NULL DEFAULT 0, n20  INT UNSIGNED NOT NULL DEFAULT 0, n10  INT UNSIGNED NOT NULL DEFAULT 0,
  coin         DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'amount of coins',
  cash_total   DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT 'notes + coins',
  online_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  collected_by INT UNSIGNED NOT NULL,
  collected_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_stall_date (stall_id, entry_date),
  KEY idx_user_date (user_id, entry_date)
) ENGINE=InnoDB;

-- Refunds given by order takers
CREATE TABLE IF NOT EXISTS refunds (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id      INT UNSIGNED NOT NULL,
  order_code    CHAR(6) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  stall_id      INT UNSIGNED NOT NULL COMMENT 'stall that took the order',
  user_id       INT UNSIGNED NOT NULL COMMENT 'order taker who gave the refund',
  item_id       INT UNSIGNED NULL,
  item_name     VARCHAR(150) NOT NULL,
  qty           INT UNSIGNED NOT NULL COMMENT 'packets refunded',
  qty_delivered INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'of them already delivered (taken back)',
  stock_back    TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = delivered packets were put back in stock',
  unit_price    DECIMAL(10,2) NOT NULL COMMENT 'price per packet incl. packaging',
  amount        DECIMAL(12,2) NOT NULL,
  payment_method VARCHAR(10) NOT NULL,
  refunded_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_stall_time (stall_id, refunded_at),
  KEY idx_user_time (user_id, refunded_at),
  KEY idx_order (order_id)
) ENGINE=InnoDB;

-- Sellers of every menu item (per date)
CREATE TABLE IF NOT EXISTS menu_item_sellers (
  menu_id   INT UNSIGNED NOT NULL,
  item_id   INT UNSIGNED NOT NULL,
  seller_id INT UNSIGNED NOT NULL,
  counter   TINYINT UNSIGNED NULL,
  PRIMARY KEY (menu_id, item_id, seller_id),
  KEY idx_seller (seller_id, menu_id),
  CONSTRAINT fk_mis_menu FOREIGN KEY (menu_id) REFERENCES menus(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='which sellers get an item on the day of a menu';

-- Small key/value store (used for the nightly password reset marker)
CREATE TABLE IF NOT EXISTS app_meta (
  k VARCHAR(40) NOT NULL PRIMARY KEY,
  v VARCHAR(255) NOT NULL
) ENGINE=InnoDB;

-- Menu of a business day (day starts at DAY_ROLLOVER_HOUR = 2 AM). When a menu exists for today, users see only its items, in the picked order.
CREATE TABLE IF NOT EXISTS menus (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  menu_date  DATE NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_menu_date (menu_date)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS menu_items (
  menu_id    INT UNSIGNED NOT NULL,
  item_id    INT UNSIGNED NOT NULL,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'order in which the super admin picked the items',
  PRIMARY KEY (menu_id, item_id),
  KEY idx_item (item_id),
  CONSTRAINT fk_mi_menu FOREIGN KEY (menu_id) REFERENCES menus(id) ON DELETE CASCADE,
  CONSTRAINT fk_mi_item FOREIGN KEY (item_id) REFERENCES items(id)
) ENGINE=InnoDB;

-- ============================================================
-- DATA: your OLD data (6 items, 5 orders, order lines) moved into "Stall 1", plus demo logins to test every role
--   admin / admin123 (super admin)   cash / cash123   stock / stock123
--   stall1 / stall123   stall2 / stall123   book1 / book123 (stall admins)
--   user / user123 (cash + online)   usercash / user123 (cash only)   useronline / user123 (online only)
--   sales / sales123 (your old seller: all 6 old items)   sales2 / sales123 (Stall 1)   sales3 / sales123 (Stall 2)
-- ============================================================
INSERT INTO stalls (id, name, type) VALUES (1, 'Stall 1', 'food'), (2, 'Stall 2', 'food'), (3, 'Book Stall 1', 'book');

INSERT INTO users (id, name, username, password, pw_plain, role, stall_id, pay_perm) VALUES
(1, 'Administrator', 'admin', '$2y$10$OsUq2v8aqiJuOiprFwbFFeo4aTfVV76KpBAJw0/36kMYYy4z5f5zq', NULL, 'super_admin', NULL, 'both'),
(2, 'Ramesh (Sales)', 'sales', '$2y$10$CzCdYidcgJ/tjm8sneEKPugoPvk1DXE5WovfAQhDtdBCTl0M6cnpC', 'sales123', 'seller', 1, 'both'),
(3, 'Demo User', 'user', '$2y$10$1Je8FC.GlXYHl38G1e13eebPYpFaNvc4bFucgNPs5Sc3Z..6t46g2', 'user123', 'user', 1, 'both'),
(4, 'Cash Collection', 'cash', '$2y$10$N4o4fOdn9KDLg4coIUjk3eA74.fc6EOdXd/pEtlvMKY.ehpBdHyG6', NULL, 'cash', NULL, 'both'),
(5, 'Stock Manager', 'stock', '$2y$10$4xDepWqZjMGog6P2TAPveuGDS0MBXGQGwI1WjHjBFzGDsb/r3IH3W', 'stock123', 'stock', NULL, 'both'),
(6, 'Stall 1 Admin', 'stall1', '$2y$10$nsgnszHZbj9p0xJqa2yoE.Je4wh7hlekulCCQBFLI26/AGMjc4X5q', NULL, 'stall_admin', 1, 'both'),
(7, 'Stall 2 Admin', 'stall2', '$2y$10$ZE0.yxiEF5kg5375AeJqZOXFkuAkStVH84J34ithS86OH8iZ9x5l6', NULL, 'stall_admin', 2, 'both'),
(8, 'Book Stall Admin', 'book1', '$2y$10$eeBkAloSS2WADtV0cPMhnulRky5RzXkNO0p6vpF25Id9n7dQqIB.q', NULL, 'stall_admin', 3, 'both'),
(9, 'Cash Taker', 'usercash', '$2y$10$fL4r3F2.d5WlW5nSCiHdkOmR3ae0iY87u4S9XQpo2GNYOabADrz7K', 'user123', 'user', 1, 'cash'),
(10, 'Online Taker', 'useronline', '$2y$10$aHSJ5kuhauesq1sxIbUJoO8xVfbkg60I1pu.hT0Z6MghU3vaUzbK6', 'user123', 'user', 1, 'online'),
(11, 'Suresh (Seller)', 'sales2', '$2y$10$cU7e9Lc1eKc/V.SDzrXM8O7iDlgTDJ3lSYqq6tIPr4bf7mbpd6VPq', 'sales123', 'seller', 1, 'both'),
(12, 'Mahesh (Seller)', 'sales3', '$2y$10$oGhe2WAy3IoYppsGwMYCiuFRXhXk7CkW/pPbyk1eD4yn/JsulpCZG', 'sales123', 'seller', 2, 'both');

-- your old items (ids 7-12): shared by all stalls; their old stock now sits in Stall 1. Demo: Kulfi (Stall 2) and a stock-only Book stall item
INSERT INTO items (id, stall_id, name, price, weight, is_active, created_at) VALUES
(7, NULL, 'soyachips', 40.00, 250.00, 1, '2026-11-22 13:53:28'),
(8, NULL, 'soya stick', 40.00, 250.00, 1, '2026-11-22 13:53:55'),
(9, NULL, 'mug dal', 20.00, 150.00, 1, '2026-11-22 13:54:15'),
(10, NULL, 'Banana Chips', 50.00, 250.00, 1, '2026-11-22 13:54:52'),
(11, NULL, 'potato chips', 50.00, 250.00, 1, '2026-11-22 13:55:47'),
(12, NULL, 'panchratna', 60.00, 250.00, 1, '2026-11-22 13:56:12'),
(13, NULL, 'Kulfi', 35.00, 90, 1, NOW()),
(14, 3, 'Notebook A4', 60.00, 250, 1, NOW());
UPDATE items SET stock_only = 1 WHERE id = 14;   -- stock-only item of the Book stall

INSERT INTO stall_items (item_id, stall_id, stock) VALUES
(7, 1, 46),
(8, 1, 48),
(9, 1, 24),
(10, 1, 108),
(11, 1, 81),
(12, 1, 35),
(7, 2, 20),
(8, 2, 20),
(13, 2, 70),
(14, 3, 30);

-- sellers: "sales" (Stall 1) gets all old items; sales2 (Stall 1) gets soyachips + soya stick; sales3 (Stall 2) gets soyachips, soya stick and Kulfi
-- => soyachips and soya stick are sold by both stalls
INSERT INTO item_sellers (item_id, seller_id) VALUES (7,2),(8,2),(9,2),(10,2),(11,2),(12,2),(7,11),(8,11),(7,12),(8,12),(13,12);

-- your old orders (taken by "user", Stall 1)
INSERT INTO `orders` (`id`, `order_code`, `stall_id`, `user_id`, `payment_method`, `total_qty`, `total_weight`, `total_amount`, `created_at`) VALUES
(1, 'X9ZbSM', 1, 3, 'online', 9, 2150.00, 390.00, '2026-11-22 13:57:27'),
(2, 'I2LzrJ', 1, 3, 'cash', 12, 2800.00, 480.00, '2026-11-22 14:01:39'),
(3, '6yhyqE', 1, 3, 'online', 11, 2450.00, 450.00, '2026-11-22 14:57:08'),
(4, '05IgDD', 1, 3, 'cash', 5, 1150.00, 220.00, '2026-11-22 15:06:16'),
(5, 'S00Dhj', 1, 3, 'online', 7, 1350.00, 230.00, '2026-11-22 15:09:31');

INSERT INTO `order_items` (`id`, `order_id`, `item_id`, `item_name`, `price`, `weight`, `qty`, `delivered_qty`) VALUES
(1, 1, 7, 'soyachips', 40.00, 250.00, 3, 0),
(2, 1, 8, 'soya stick', 40.00, 250.00, 1, 0),
(3, 1, 9, 'mug dal', 20.00, 150.00, 1, 0),
(4, 1, 10, 'Banana Chips', 50.00, 250.00, 1, 0),
(5, 1, 11, 'potato chips', 50.00, 250.00, 2, 0),
(6, 1, 12, 'panchratna', 60.00, 250.00, 1, 0),
(7, 2, 8, 'soya stick', 40.00, 250.00, 7, 0),
(8, 2, 9, 'mug dal', 20.00, 150.00, 2, 0),
(9, 2, 10, 'Banana Chips', 50.00, 250.00, 1, 0),
(10, 2, 11, 'potato chips', 50.00, 250.00, 1, 0),
(11, 2, 12, 'panchratna', 60.00, 250.00, 1, 0),
(12, 3, 7, 'soyachips', 40.00, 250.00, 1, 0),
(13, 3, 8, 'soya stick', 40.00, 250.00, 1, 0),
(14, 3, 9, 'mug dal', 20.00, 150.00, 3, 0),
(15, 3, 10, 'Banana Chips', 50.00, 250.00, 1, 0),
(16, 3, 11, 'potato chips', 50.00, 250.00, 4, 0),
(17, 3, 12, 'panchratna', 60.00, 250.00, 1, 0),
(18, 4, 8, 'soya stick', 40.00, 250.00, 1, 0),
(19, 4, 9, 'mug dal', 20.00, 150.00, 1, 0),
(20, 4, 10, 'Banana Chips', 50.00, 250.00, 1, 0),
(21, 4, 11, 'potato chips', 50.00, 250.00, 1, 0),
(22, 4, 12, 'panchratna', 60.00, 250.00, 1, 0),
(23, 5, 8, 'soya stick', 40.00, 250.00, 1, 0),
(24, 5, 9, 'mug dal', 20.00, 150.00, 4, 0),
(25, 5, 11, 'potato chips', 50.00, 250.00, 1, 0),
(26, 5, 12, 'panchratna', 60.00, 250.00, 1, 0);

-- 14. settings page (super admin): cash categories ON/OFF + manageable cash rounds
CREATE TABLE IF NOT EXISTS app_settings (
  k VARCHAR(60) NOT NULL PRIMARY KEY,
  v VARCHAR(255) NOT NULL DEFAULT ''
) ENGINE=InnoDB COMMENT='key/value settings (cash_cats_off = categories that are OFF)';

CREATE TABLE IF NOT EXISTS cash_rounds (
  round_no   TINYINT UNSIGNED NOT NULL PRIMARY KEY COMMENT 'number stored in cash_entries.round_no',
  start_time TIME NOT NULL,
  time_lock  TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = opens at its time, 0 = can be filled any time',
  is_active  TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0 = archived (kept for old reports)'
) ENGINE=InnoDB;
INSERT IGNORE INTO cash_rounds (round_no, start_time, time_lock, is_active) VALUES (1, '17:00:00', 1, 1), (2, '19:00:00', 1, 1), (3, '21:00:00', 1, 1);


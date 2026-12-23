-- Upgrade an OLD single-stall database (admin / user / sales roles) to the multi-stall structure.
-- Run ONCE in phpMyAdmin on the existing `order_management` database. Take a backup first.
--  * old Admin  -> Super Admin       * old Sales Person -> Seller of "Stall 1"
--  * old User   -> order taker of "Stall 1" (cash + online)
--  * all existing items and orders move to "Stall 1" (food); every seller gets every item
--  * the passwords of users / sellers are reset at 2 AM from now on (the first reset shows them to the admins)
USE order_management;

CREATE TABLE IF NOT EXISTS stalls (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(100) NOT NULL,
  type       ENUM('food','book') NOT NULL DEFAULT 'food',
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
INSERT IGNORE INTO stalls (id, name, type) VALUES (1, 'Stall 1', 'food');

-- very old databases may not have the stock column yet (safe if it already exists)
ALTER TABLE items ADD COLUMN IF NOT EXISTS stock INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'packets available';
ALTER TABLE items ADD COLUMN IF NOT EXISTS stock_only TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = added by a stall admin for stock orders only';
-- items of Book stalls (none yet in an old database) would be stock-only

ALTER TABLE users MODIFY role ENUM('admin','user','sales','super_admin','stall_admin','seller','cash','stock') NOT NULL DEFAULT 'user';
UPDATE users SET role = 'super_admin' WHERE role = 'admin';
UPDATE users SET role = 'seller' WHERE role = 'sales';
ALTER TABLE users MODIFY role ENUM('super_admin','stall_admin','user','seller','cash','stock') NOT NULL DEFAULT 'user';
ALTER TABLE users
  ADD COLUMN pw_plain VARCHAR(40) NULL COMMENT 'current password shown to admins; only for roles whose password is reset nightly (user, seller, stock)' AFTER password,
  ADD COLUMN stall_id INT UNSIGNED NULL AFTER role,
  ADD COLUMN pay_perm ENUM('cash','online','both') NOT NULL DEFAULT 'both' AFTER stall_id,
  ADD KEY idx_stall (stall_id),
  ADD CONSTRAINT fk_users_stall FOREIGN KEY (stall_id) REFERENCES stalls(id);
UPDATE users SET stall_id = 1 WHERE role IN ('user', 'seller');

-- items become shared by all stalls (stall_id stays NULL); the stock moves into stall_items (per stall) -> old stock goes to Stall 1
ALTER TABLE items
  ADD COLUMN stall_id INT UNSIGNED NULL AFTER id,
  ADD KEY idx_stall (stall_id),
  ADD CONSTRAINT fk_items_stall FOREIGN KEY (stall_id) REFERENCES stalls(id);
CREATE TABLE IF NOT EXISTS stall_items (
  item_id  INT UNSIGNED NOT NULL,
  stall_id INT UNSIGNED NOT NULL,
  stock    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'packets available',
  PRIMARY KEY (item_id, stall_id),
  KEY idx_stall (stall_id),
  CONSTRAINT fk_si_item  FOREIGN KEY (item_id)  REFERENCES items(id) ON DELETE CASCADE,
  CONSTRAINT fk_si_stall FOREIGN KEY (stall_id) REFERENCES stalls(id)
) ENGINE=InnoDB;
INSERT IGNORE INTO stall_items (item_id, stall_id, stock) SELECT id, 1, stock FROM items;
ALTER TABLE items DROP COLUMN stock;

CREATE TABLE IF NOT EXISTS item_sellers (
  item_id   INT UNSIGNED NOT NULL,
  seller_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (item_id, seller_id),
  KEY idx_seller (seller_id),
  CONSTRAINT fk_is_item   FOREIGN KEY (item_id)   REFERENCES items(id) ON DELETE CASCADE,
  CONSTRAINT fk_is_seller FOREIGN KEY (seller_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
INSERT INTO item_sellers (item_id, seller_id) SELECT i.id, u.id FROM items i JOIN users u ON u.role = 'seller';

ALTER TABLE orders
  ADD COLUMN stall_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER order_code,
  ADD KEY idx_stall (stall_id, created_at),
  ADD CONSTRAINT fk_orders_stall FOREIGN KEY (stall_id) REFERENCES stalls(id);
ALTER TABLE orders ALTER COLUMN stall_id DROP DEFAULT;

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

CREATE TABLE IF NOT EXISTS cash_entries (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stall_id     INT UNSIGNED NOT NULL,
  entry_date   DATE NOT NULL,
  round_no     TINYINT UNSIGNED NOT NULL,
  category     VARCHAR(20) NOT NULL,
  n500 INT UNSIGNED NOT NULL DEFAULT 0, n200 INT UNSIGNED NOT NULL DEFAULT 0, n100 INT UNSIGNED NOT NULL DEFAULT 0,
  n50  INT UNSIGNED NOT NULL DEFAULT 0, n20  INT UNSIGNED NOT NULL DEFAULT 0, n10  INT UNSIGNED NOT NULL DEFAULT 0,
  n5   INT UNSIGNED NOT NULL DEFAULT 0, n2   INT UNSIGNED NOT NULL DEFAULT 0, n1   INT UNSIGNED NOT NULL DEFAULT 0,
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


CREATE TABLE IF NOT EXISTS app_meta (
  k VARCHAR(40) NOT NULL PRIMARY KEY,
  v VARCHAR(255) NOT NULL
) ENGINE=InnoDB;

-- packaging charge
ALTER TABLE items       ADD COLUMN IF NOT EXISTS pack_charge DECIMAL(10,2) NOT NULL DEFAULT 0;
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS pack_charge DECIMAL(10,2) NOT NULL DEFAULT 0;

-- menus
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

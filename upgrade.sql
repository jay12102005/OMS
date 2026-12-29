-- ============================================================================================================
-- UPGRADE QUERIES  -  run this on your EXISTING database. Nothing is deleted, no need to drop the database.
-- phpMyAdmin: select the `order_management` database -> SQL tab -> paste all -> Go.
-- It is safe to run again and again: every step first checks whether it is already done.
-- It brings ANY earlier version of this project up to the latest one (v10):
--   * items become shared by all stalls; the stock moves to the new table stall_items (stock per stall)
--   * items.stock_only (items added by a stall admin only for stock orders)
--   * online_collections (Online Collection of the Cash Collection role)
-- (Take a quick Export backup first, as always.)
-- ============================================================================================================
USE order_management;

-- 1) items: stock_only flag; stall_id may be empty (NULL = item shared by all stalls)
ALTER TABLE items ADD COLUMN IF NOT EXISTS stock_only TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = added by a stall admin for stock orders only; never shown to users or sellers';
ALTER TABLE items MODIFY stall_id INT UNSIGNED NULL COMMENT 'only for stock_only items: the stall that created it';

-- 2) stock per stall
CREATE TABLE IF NOT EXISTS stall_items (
  item_id  INT UNSIGNED NOT NULL,
  stall_id INT UNSIGNED NOT NULL,
  stock    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'packets available',
  PRIMARY KEY (item_id, stall_id),
  KEY idx_stall (stall_id),
  CONSTRAINT fk_si_item  FOREIGN KEY (item_id)  REFERENCES items(id) ON DELETE CASCADE,
  CONSTRAINT fk_si_stall FOREIGN KEY (stall_id) REFERENCES stalls(id)
) ENGINE=InnoDB;

-- 3) move the old items.stock into stall_items (only if the old stock column still exists)
SET @has_stock = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items' AND COLUMN_NAME = 'stock');
SET @sql = IF(@has_stock > 0,
  'INSERT IGNORE INTO stall_items (item_id, stall_id, stock) SELECT id, stall_id, stock FROM items WHERE stall_id IS NOT NULL',
  'SELECT ''stock already moved''');
PREPARE s1 FROM @sql; EXECUTE s1; DEALLOCATE PREPARE s1;

-- 4) every normal item is shared by all stalls; the old stock column is not needed any more
UPDATE items SET stall_id = NULL WHERE stock_only = 0;
ALTER TABLE items DROP COLUMN IF EXISTS stock;

-- 5) a stall always has a stock row for the items its sellers sell
INSERT IGNORE INTO stall_items (item_id, stall_id, stock)
  SELECT DISTINCT x.item_id, u.stall_id, 0 FROM item_sellers x JOIN users u ON u.id = x.seller_id WHERE u.stall_id IS NOT NULL;

-- 6) Online collection (Cash Collection role)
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

-- 4) packaging charge (item option + what the user chose on each order line; order_items.price already includes it)
ALTER TABLE items       ADD COLUMN IF NOT EXISTS pack_charge DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'packaging charge per packet; 0 = item has no packaging option';
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS pack_charge DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'packaging charge per packet already included in price (0 = no packaging)';

-- 5) menus (create a menu for a date from the items; users see today's menu only)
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

-- 6) speed: reports filter deliveries by date
ALTER TABLE deliveries ADD KEY IF NOT EXISTS idx_delivered (delivered_at);

-- 7) speed: calculated 'still pending' flag + index for the seller order list (nothing to fill in, the database keeps it up to date)
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS is_open TINYINT(1) AS (delivered_qty < qty) STORED COMMENT 'calculated: 1 while some packets are still not delivered';
ALTER TABLE order_items ADD KEY IF NOT EXISTS idx_open_item (is_open, item_id, order_id);

-- 8) central stock (stock manager adds it, stall admins can order only up to it) + counter number of a seller
ALTER TABLE items ADD COLUMN IF NOT EXISTS warehouse_stock INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'central stock added by the stock manager; stock orders are limited to it';
ALTER TABLE users ADD COLUMN IF NOT EXISTS counter TINYINT UNSIGNED NULL COMMENT 'counter number (1-20) of a seller';

-- 9) cash / online collected from order takers (users) by the stall admin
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

-- 10) refunds given by order takers
ALTER TABLE orders ADD COLUMN IF NOT EXISTS refund_total DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT 'money already refunded on this order';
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

-- 11) sellers of an item are chosen per menu (per date)
CREATE TABLE IF NOT EXISTS menu_item_sellers (
  menu_id   INT UNSIGNED NOT NULL,
  item_id   INT UNSIGNED NOT NULL,
  seller_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (menu_id, item_id, seller_id),
  KEY idx_seller (seller_id, menu_id),
  CONSTRAINT fk_mis_menu FOREIGN KEY (menu_id) REFERENCES menus(id) ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='which sellers get an item on the day of a menu';

-- 12. counter of each seller per menu item
ALTER TABLE menu_item_sellers ADD COLUMN IF NOT EXISTS counter TINYINT UNSIGNED NULL COMMENT 'counter (1-20) this seller serves the item from on that day';

-- 12b. cash rounds: coins (5, 2, 1) are now one amount instead of counts
ALTER TABLE cash_entries ADD COLUMN IF NOT EXISTS coin DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'coins amount (replaces the 5/2/1 counts)';
UPDATE cash_entries SET coin = coin + n5*5 + n2*2 + n1, n5 = 0, n2 = 0, n1 = 0 WHERE n5 + n2 + n1 > 0;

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


-- 15. password protection: users ticked in Settings > Password protection keep their password at the daily change
ALTER TABLE users ADD COLUMN IF NOT EXISTS pw_locked TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = password is never changed by the daily reset' AFTER pw_plain;


-- 16. MULTI EVENT: every event has its own stalls, users, items, menus, settings and cash rounds. All your OLD data becomes "Event 1".
CREATE TABLE IF NOT EXISTS events (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(120) NOT NULL,
  is_active  TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'only one event is active: its name is on the login page and only its users can log in',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
INSERT INTO events (id, name, is_active) SELECT 1, 'Event 1', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM events);

-- main super admin (own login page: main/login.php). First login: username MAINADMIN, password MAIN123 - change it at once in the main panel.
CREATE TABLE IF NOT EXISTS main_admins (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(100) NOT NULL,
  username   VARCHAR(50)  NOT NULL UNIQUE,
  password   VARCHAR(255) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
INSERT INTO main_admins (name, username, password) SELECT 'Main Admin', 'MAINADMIN', '$2y$10$M6v.iFYXo0QhNyOJNfWA/OhM85IwOPB9fgheFjZNUTSgAO4sGmhZG' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM main_admins);

-- event_id on the tables everything else hangs on (orders, cash, stock ... belong to an event through their stall / user / item)
ALTER TABLE stalls ADD COLUMN IF NOT EXISTS event_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;
ALTER TABLE users  ADD COLUMN IF NOT EXISTS event_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;
ALTER TABLE items  ADD COLUMN IF NOT EXISTS event_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;
ALTER TABLE menus  ADD COLUMN IF NOT EXISTS event_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id;
ALTER TABLE stalls ALTER COLUMN event_id DROP DEFAULT;
ALTER TABLE users  ALTER COLUMN event_id DROP DEFAULT;
ALTER TABLE items  ALTER COLUMN event_id DROP DEFAULT;
ALTER TABLE menus  ALTER COLUMN event_id DROP DEFAULT;
ALTER TABLE stalls ADD INDEX IF NOT EXISTS idx_event (event_id);
ALTER TABLE items  ADD INDEX IF NOT EXISTS idx_event (event_id);
-- a username only has to be unique inside its event, a menu date inside its event
ALTER TABLE users DROP INDEX IF EXISTS username;
ALTER TABLE users ADD UNIQUE INDEX IF NOT EXISTS uq_event_user (event_id, username);
ALTER TABLE menus DROP INDEX IF EXISTS uq_menu_date;
ALTER TABLE menus ADD UNIQUE INDEX IF NOT EXISTS uq_event_menu (event_id, menu_date);

-- settings and cash rounds per event (copied from the old tables for Event 1)
CREATE TABLE IF NOT EXISTS event_settings (
  event_id INT UNSIGNED NOT NULL,
  k        VARCHAR(60)  NOT NULL,
  v        VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (event_id, k)
) ENGINE=InnoDB;
INSERT IGNORE INTO event_settings (event_id, k, v) SELECT 1, k, v FROM app_settings;
CREATE TABLE IF NOT EXISTS event_rounds (
  event_id   INT UNSIGNED NOT NULL,
  round_no   TINYINT UNSIGNED NOT NULL COMMENT 'number stored in cash_entries.round_no',
  start_time TIME NOT NULL,
  time_lock  TINYINT(1) NOT NULL DEFAULT 1,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (event_id, round_no)
) ENGINE=InnoDB;
INSERT IGNORE INTO event_rounds (event_id, round_no, start_time, time_lock, is_active) SELECT 1, round_no, start_time, time_lock, is_active FROM cash_rounds;
-- the password change marker of Event 1
INSERT IGNORE INTO app_meta (k, v) SELECT 'pw_reset_slot_1', v FROM app_meta WHERE k = 'pw_reset_slot';

-- 17. CATEGORIES: every stall has 3 categories (Garam / Namkeen / Ice). Items, menus, users and sellers belong to ONE category. All OLD data becomes "Garam" (nasta).
ALTER TABLE items  ADD COLUMN IF NOT EXISTS category VARCHAR(10) NOT NULL DEFAULT 'nasta' AFTER event_id;
ALTER TABLE menus  ADD COLUMN IF NOT EXISTS category VARCHAR(10) NOT NULL DEFAULT 'nasta' AFTER event_id;
ALTER TABLE users  ADD COLUMN IF NOT EXISTS category VARCHAR(10) NULL DEFAULT NULL AFTER stall_id;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS category VARCHAR(10) NOT NULL DEFAULT 'nasta' AFTER stall_id;
UPDATE users SET category = 'nasta' WHERE role IN ('user','seller') AND category IS NULL;
-- one menu per event, category and day
ALTER TABLE menus DROP INDEX IF EXISTS uq_event_menu;
ALTER TABLE menus ADD UNIQUE INDEX IF NOT EXISTS uq_event_cat_menu (event_id, category, menu_date);
ALTER TABLE items  ADD INDEX IF NOT EXISTS idx_cat (event_id, category);
ALTER TABLE orders ADD INDEX IF NOT EXISTS idx_ocat (category);

-- 18. DYNAMIC CATEGORIES + CATEGORY ACCESS PER STALL. The super admin can create more categories (Settings > Categories) and chooses, stall by stall, which categories the stall works with.
--     Existing events keep Garam / Namkeen / Ice, and every existing food stall keeps all of them (nothing changes until you uncheck something).
CREATE TABLE IF NOT EXISTS categories (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id   INT UNSIGNED NOT NULL,
  cat_key    VARCHAR(10)  NOT NULL COMMENT 'nasta / namkeen / ice for the first three, c<id> for the ones you create',
  name       VARCHAR(60)  NULL COMMENT 'NULL = the built-in translated name',
  icon       VARCHAR(8)   NULL,
  sort_order INT NOT NULL DEFAULT 0,
  UNIQUE KEY uq_event_cat (event_id, cat_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO categories (event_id, cat_key, sort_order)
  SELECT e.id, k.cat_key, k.o FROM events e JOIN (SELECT 'nasta' AS cat_key, 1 AS o UNION ALL SELECT 'namkeen', 2 UNION ALL SELECT 'ice', 3) k;
CREATE TABLE IF NOT EXISTS stall_categories (
  stall_id INT UNSIGNED NOT NULL,
  cat_key  VARCHAR(10)  NOT NULL,
  PRIMARY KEY (stall_id, cat_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO stall_categories (stall_id, cat_key)
  SELECT s.id, c.cat_key FROM stalls s JOIN categories c ON c.event_id = s.event_id WHERE s.type = 'food';

-- 19. STALL ADMIN CATEGORIES: a stall admin can be limited to some of the stall's categories (Users page > stall admin row). NULL = all categories of the stall (every old stall admin keeps working as before).
ALTER TABLE users ADD COLUMN IF NOT EXISTS admin_cats VARCHAR(255) NULL DEFAULT NULL COMMENT 'stall admin only: comma separated category keys he manages; NULL = all categories of his stall' AFTER category;

-- 20. DIRECT COLLECTION: for a category that is OFF (Settings) but ticked for a stall - the stall admin enters cash / online money without any user, as many times as needed.
CREATE TABLE IF NOT EXISTS direct_collections (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  stall_id INT UNSIGNED NOT NULL,
  category VARCHAR(20) NOT NULL,
  entry_date DATE NOT NULL,
  cash_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  online_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  submitted_by INT UNSIGNED NOT NULL,
  submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_stall_date (stall_id, entry_date),
  KEY idx_cat (category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 21. EDIT PERMISSION: the cash person unlocks the stall admin's cash / online collection of one stall + day for ONE correction (Settings > Multi collection decides if a mode can be collected many times or only once).
CREATE TABLE IF NOT EXISTS collection_unlocks (
  stall_id INT UNSIGNED NOT NULL,
  entry_date DATE NOT NULL,
  mode ENUM('cash','online') NOT NULL,
  unlocked_by INT UNSIGNED NOT NULL,
  unlocked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (stall_id, entry_date, mode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 22. DAY SUBMIT + EDIT PERMISSION: the cash person can submit a day (once) even when some rounds / categories are empty; after that only the super admin can allow ONE edit round (cash_day_edits) - the cash person edits that date and submits the day again.
CREATE TABLE IF NOT EXISTS cash_day_edits (
  stall_id INT UNSIGNED NOT NULL,
  entry_date DATE NOT NULL,
  granted_by INT UNSIGNED NOT NULL,
  granted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (stall_id, entry_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE cash_days ADD COLUMN IF NOT EXISTS edit_count INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE cash_days ADD COLUMN IF NOT EXISTS edited_at TIMESTAMP NULL DEFAULT NULL;

-- 23. ONLINE COLLECTION BY CATEGORY: the cash person records online money per category (old rows stay without a category); the Edit permission of the online money is per category too.
ALTER TABLE online_collections ADD COLUMN IF NOT EXISTS category VARCHAR(20) NULL DEFAULT NULL AFTER stall_id;
ALTER TABLE collection_unlocks MODIFY mode VARCHAR(40) NOT NULL;

-- 24. CARRY FORWARD OF STALL STOCK + FIRST ASSIGN: per item "carry forward" (yes = yesterday's stall stock stays and the first assign is done only once; no = the stall stock starts from 0 every day and the stock manager does the first assign again). Existing items stay "yes" (as before).
ALTER TABLE items ADD COLUMN IF NOT EXISTS carry_forward TINYINT(1) NOT NULL DEFAULT 1;
CREATE TABLE IF NOT EXISTS stock_first_assign (
  id INT AUTO_INCREMENT PRIMARY KEY,
  stall_id INT NOT NULL,
  item_id INT NOT NULL,
  assign_date DATE NOT NULL,
  qty INT NOT NULL,
  assigned_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_item_stall (item_id, stall_id, assign_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 25. ITEM BARCODE / NUMBER (e.g. RE00-1): first field of the Add item form, unique within an event (old items stay empty)
ALTER TABLE items ADD COLUMN IF NOT EXISTS barcode VARCHAR(60) NULL DEFAULT NULL AFTER name;
CREATE UNIQUE INDEX IF NOT EXISTS u_item_barcode ON items (event_id, barcode);

-- 26. ORDER SYSTEM PER CATEGORY: 'scan' = Scan & Delivery (as always), 'barcode' = Barcode system (the user scans the item barcodes, takes cash / online and hands the items over; no seller). Existing categories stay 'scan'.
ALTER TABLE categories ADD COLUMN IF NOT EXISTS order_mode VARCHAR(10) NOT NULL DEFAULT 'scan';

-- 27. STOCK ORDER: the stock manager can change the quantity before dispatch; req_qty keeps what the stall admin originally asked for
ALTER TABLE stock_order_items ADD COLUMN IF NOT EXISTS req_qty INT NULL DEFAULT NULL;

-- 28. STOCK RETURN: the stall admin returns stock to the godown; the stock manager can change the quantity and verifies it (then it goes back to the godown)
CREATE TABLE IF NOT EXISTS stock_returns (
  id INT AUTO_INCREMENT PRIMARY KEY,
  stall_id INT NOT NULL,
  created_by INT NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'pending',
  verified_by INT NULL,
  verified_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_stall (stall_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS stock_return_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  return_id INT NOT NULL,
  item_id INT NOT NULL,
  item_name VARCHAR(150) NOT NULL,
  qty INT NOT NULL,
  req_qty INT NULL DEFAULT NULL,
  KEY k_ret (return_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 29. REFUND: the packaging part of a refund is stored separately (the refund amount already includes it); old refunds stay 0
ALTER TABLE refunds ADD COLUMN IF NOT EXISTS pack_amount DECIMAL(10,2) NOT NULL DEFAULT 0;

-- 30. STAFF OF THE MAIN ADMIN: extra main logins (main/users.php) that can open every event but only see the pages that were ticked for them. Existing main logins stay owners (is_owner = 1).
ALTER TABLE main_admins ADD COLUMN IF NOT EXISTS is_owner TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE main_admins ADD COLUMN IF NOT EXISTS perms VARCHAR(255) NOT NULL DEFAULT '';
ALTER TABLE main_admins ADD COLUMN IF NOT EXISTS is_active TINYINT(1) NOT NULL DEFAULT 1;

-- 31. E-MAIL OF THE MAIN ADMIN (backup + verification code when an event is deleted); change it on the main panel > Change password
ALTER TABLE main_admins ADD COLUMN IF NOT EXISTS email VARCHAR(150) NOT NULL DEFAULT 'bhaktigu@in.smvs.org';

-- 32. FUND CREATOR: a new role (users.role 'fund') + funds given to stall admins. Stall admin asks (Take funds), the Fund Creator accepts (Give); the return is entered by both sides and shows Tally when equal. Nothing here is linked to any other report.
ALTER TABLE users MODIFY role ENUM('super_admin','stall_admin','user','seller','cash','stock','fund') NOT NULL DEFAULT 'user';
CREATE TABLE IF NOT EXISTS fund_gives (
  id INT AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  stall_id INT UNSIGNED NOT NULL,
  admin_id INT UNSIGNED NOT NULL COMMENT 'the stall admin (users.id)',
  give_date DATE NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  accepted TINYINT(1) NOT NULL DEFAULT 0,
  accepted_at DATETIME NULL,
  accepted_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_ev_date (event_id, give_date),
  KEY k_admin (admin_id, give_date),
  KEY k_stall (stall_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS fund_returns (
  id INT AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  stall_id INT UNSIGNED NOT NULL,
  admin_id INT UNSIGNED NOT NULL,
  ret_date DATE NOT NULL,
  claim DECIMAL(12,2) NULL COMMENT 'figure of the stall admin',
  got DECIMAL(12,2) NULL COMMENT 'figure of the Fund Creator',
  claim_at DATETIME NULL,
  got_at DATETIME NULL,
  got_by INT UNSIGNED NULL,
  UNIQUE KEY uq_admin_date (admin_id, ret_date),
  KEY k_ev (event_id, ret_date),
  KEY k_stall (stall_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 33. FUND CLAIM + NOTES FORMAT (500,200,100,50,20,10,5,2,1). The Fund Creator adds his notes (fund_claims), a stall admin asks for notes (fund_gives n500..n1), the Fund Creator takes the return as notes (fund_returns n500..n1). Tally is still checked on the total amount only. Old rows stay valid (their note counts are 0).
CREATE TABLE IF NOT EXISTS fund_claims (
  id INT AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL COMMENT 'the Fund Creator (users.id)',
  n500 INT UNSIGNED NOT NULL DEFAULT 0, n200 INT UNSIGNED NOT NULL DEFAULT 0, n100 INT UNSIGNED NOT NULL DEFAULT 0, n50 INT UNSIGNED NOT NULL DEFAULT 0, n20 INT UNSIGNED NOT NULL DEFAULT 0,
  n10 INT UNSIGNED NOT NULL DEFAULT 0, n5 INT UNSIGNED NOT NULL DEFAULT 0, n2 INT UNSIGNED NOT NULL DEFAULT 0, n1 INT UNSIGNED NOT NULL DEFAULT 0,
  total DECIMAL(12,2) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_user (user_id, event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE fund_gives ADD COLUMN IF NOT EXISTS n500 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_gives ADD COLUMN IF NOT EXISTS n200 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_gives ADD COLUMN IF NOT EXISTS n100 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_gives ADD COLUMN IF NOT EXISTS n50 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_gives ADD COLUMN IF NOT EXISTS n20 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_gives ADD COLUMN IF NOT EXISTS n10 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_gives ADD COLUMN IF NOT EXISTS n5 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_gives ADD COLUMN IF NOT EXISTS n2 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_gives ADD COLUMN IF NOT EXISTS n1 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_returns ADD COLUMN IF NOT EXISTS n500 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_returns ADD COLUMN IF NOT EXISTS n200 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_returns ADD COLUMN IF NOT EXISTS n100 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_returns ADD COLUMN IF NOT EXISTS n50 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_returns ADD COLUMN IF NOT EXISTS n20 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_returns ADD COLUMN IF NOT EXISTS n10 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_returns ADD COLUMN IF NOT EXISTS n5 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_returns ADD COLUMN IF NOT EXISTS n2 INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE fund_returns ADD COLUMN IF NOT EXISTS n1 INT UNSIGNED NOT NULL DEFAULT 0;

-- 34. STALL MENU: STOP / START of an item for a stall. A stopped item is still shown to the Coupon Cashier but cannot be ordered (even with stock). The stop is for one business day (stop_day = that day) and ends by itself.
ALTER TABLE stall_items ADD COLUMN IF NOT EXISTS stop_day DATE NULL COMMENT 'business day on which the stall admin stopped this item (NULL = not stopped)';

-- 35. EVENT: the super admin name / username / password typed when the event is created, kept ONLY to show them to the main admin on the Events page (old events show name + username; the password is not known for them)
ALTER TABLE events ADD COLUMN IF NOT EXISTS admin_name VARCHAR(100) NULL;
ALTER TABLE events ADD COLUMN IF NOT EXISTS admin_username VARCHAR(30) NULL;
ALTER TABLE events ADD COLUMN IF NOT EXISTS admin_password VARCHAR(100) NULL;

-- 36. REFUND REQUESTS: the Coupon Cashier sends a request, the Stall Admin (or Super Admin) accepts / rejects it; accepting gives the refund.
CREATE TABLE IF NOT EXISTS refund_requests (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  stall_id INT UNSIGNED NOT NULL,
  order_id INT UNSIGNED NOT NULL,
  order_code VARCHAR(12) NOT NULL,
  user_id INT UNSIGNED NOT NULL COMMENT 'the Coupon Cashier who asked',
  total_qty INT UNSIGNED NOT NULL DEFAULT 0,
  total_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
  stock_back TINYINT(1) NOT NULL DEFAULT 0,
  status ENUM('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_by INT UNSIGNED NULL,
  decided_at DATETIME NULL,
  KEY idx_rfq_stall (stall_id, status),
  KEY idx_rfq_user (user_id, created_at),
  KEY idx_rfq_order (order_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS refund_request_items (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  request_id INT UNSIGNED NOT NULL,
  order_item_id INT UNSIGNED NOT NULL,
  item_name VARCHAR(150) NOT NULL,
  qty INT UNSIGNED NOT NULL,
  unit_price DECIMAL(10,2) NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  KEY idx_rfqi_req (request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- phone / browser notifications (Web Push): one row per device that allowed notifications
CREATE TABLE IF NOT EXISTS push_subscriptions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  endpoint_hash CHAR(64) NOT NULL,
  endpoint TEXT NOT NULL,
  p256dh VARCHAR(200) NOT NULL,
  auth VARCHAR(100) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_push_endpoint (endpoint_hash),
  KEY idx_push_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS push_config (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  public_key VARCHAR(200) NOT NULL,
  private_pem TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 37. ORDER CODES PER EVENT: the 6-character order code is now unique INSIDE one event (another event may use the same code).
ALTER TABLE orders ADD COLUMN IF NOT EXISTS event_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER order_code;
UPDATE orders o JOIN stalls s ON s.id = o.stall_id SET o.event_id = s.event_id WHERE o.event_id = 0;
ALTER TABLE orders ADD UNIQUE INDEX IF NOT EXISTS uq_order_event_code (event_id, order_code);
ALTER TABLE orders DROP INDEX IF EXISTS uq_order_code;

-- 38. DAMAGE RETURN: the stall admin sends damaged packets for approval; the stall stock goes down at once. The super admin approves (the packets are added to
--     the item's DAMAGE stock, not to the godown stock) or rejects (the packets go back to the stall stock).
ALTER TABLE items ADD COLUMN IF NOT EXISTS damage_stock INT NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS damage_returns (
  id INT AUTO_INCREMENT PRIMARY KEY,
  stall_id INT NOT NULL,
  created_by INT NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'pending',
  decided_by INT NULL,
  decided_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_stall (stall_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS damage_return_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  return_id INT NOT NULL,
  item_id INT NOT NULL,
  item_name VARCHAR(150) NOT NULL,
  qty INT NOT NULL,
  KEY k_ret (return_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 39. BHET (offering): the stall admin gives items as Bhet (qty + photo). The stall stock goes down at once. The value (qty x price) is kept ONLY in these tables
--     and is used by no report. The super admin sees the records (photo, items, value) on the Bhet records page.
CREATE TABLE IF NOT EXISTS bhet_records (
  id INT AUTO_INCREMENT PRIMARY KEY,
  stall_id INT NOT NULL,
  created_by INT NOT NULL,
  total_value DECIMAL(12,2) NOT NULL DEFAULT 0,
  photo VARCHAR(80) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_stall (stall_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS bhet_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  bhet_id INT NOT NULL,
  item_id INT NOT NULL,
  item_name VARCHAR(150) NOT NULL,
  qty INT NOT NULL,
  price DECIMAL(10,2) NOT NULL DEFAULT 0,
  KEY k_bhet (bhet_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 40. STOCK PREDICTION: a number the super admin can write on the Items page (add / edit). It is only shown there and is used by nothing else.
ALTER TABLE items ADD COLUMN IF NOT EXISTS stock_prediction INT NULL DEFAULT NULL;

-- 41. GUJARATI + ENGLISH item names: item-name columns are utf8mb4 (latin1 columns turn Gujarati letters into ?). A table that does not exist is skipped.
SET NAMES utf8mb4;
SET @q = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items') > 0, 'ALTER TABLE items MODIFY name VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL, MODIFY barcode VARCHAR(60) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL', 'SELECT 1'); PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @q = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items') > 0, 'ALTER TABLE order_items MODIFY item_name VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL', 'SELECT 1'); PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @q = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_order_items') > 0, 'ALTER TABLE stock_order_items MODIFY item_name VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL', 'SELECT 1'); PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @q = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_return_items') > 0, 'ALTER TABLE stock_return_items MODIFY item_name VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL', 'SELECT 1'); PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @q = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'refunds') > 0, 'ALTER TABLE refunds MODIFY item_name VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL', 'SELECT 1'); PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @q = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'refund_request_items') > 0, 'ALTER TABLE refund_request_items MODIFY item_name VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL', 'SELECT 1'); PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @q = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'damage_return_items') > 0, 'ALTER TABLE damage_return_items MODIFY item_name VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL', 'SELECT 1'); PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @q = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bhet_items') > 0, 'ALTER TABLE bhet_items MODIFY item_name VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL', 'SELECT 1'); PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;
SET @q = IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'categories') > 0, 'ALTER TABLE categories MODIFY name VARCHAR(60) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL', 'SELECT 1'); PREPARE st FROM @q; EXECUTE st; DEALLOCATE PREPARE st;

-- 42. DATE-RANGE MENU = ONE CARD: the days made together by a date range share one range_id. The UPDATE also joins the range menus that were already made
--     (3 or more menus of one event + category that were saved in the same minute).
ALTER TABLE menus ADD COLUMN IF NOT EXISTS range_id INT UNSIGNED NULL DEFAULT NULL;
UPDATE menus m JOIN (SELECT event_id, category, UNIX_TIMESTAMP(created_at) DIV 60 AS mn, MIN(id) AS gid FROM menus GROUP BY event_id, category, UNIX_TIMESTAMP(created_at) DIV 60 HAVING COUNT(*) >= 3) g
  ON g.event_id = m.event_id AND g.category = m.category AND g.mn = UNIX_TIMESTAMP(m.created_at) DIV 60 SET m.range_id = g.gid WHERE m.range_id IS NULL;

-- 43. DIRECT COLLECTION EDIT REQUESTS: the stall admin sends a request for an entry (instead of deleting it); the super admin accepts (that ONE entry can be edited once) or rejects.
CREATE TABLE IF NOT EXISTS direct_edit_requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  direct_id INT NOT NULL,
  stall_id INT NOT NULL,
  requested_by INT NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'pending',
  decided_by INT NULL,
  decided_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_direct (direct_id, status),
  KEY k_stall (stall_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 44. DIRECT COLLECTION: cash is entered as note counts (500/200/100/50/20/10 + coin) like the Coupon Cashier collection; cash_amount stays the total.
ALTER TABLE direct_collections
  ADD COLUMN IF NOT EXISTS n500 INT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS n200 INT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS n100 INT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS n50 INT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS n20 INT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS n10 INT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS coin DECIMAL(12,2) NOT NULL DEFAULT 0;
-- old entries had only a total: show it as coin / loose amount so the edit card still adds up
UPDATE direct_collections SET coin = cash_amount WHERE cash_amount > 0 AND coin = 0 AND n500 + n200 + n100 + n50 + n20 + n10 = 0;

-- 45. DIRECT COLLECTION: the super admin can open an Edit or a Delete of ANY entry for the stall admin (kind of the permission)
ALTER TABLE direct_edit_requests ADD COLUMN IF NOT EXISTS kind VARCHAR(8) NOT NULL DEFAULT 'edit';

-- 46. BOOK STALL SECTION: every event can have ONE "book" twin event (events.parent_id = the food event, events.section = 'book').
-- The twin has its own stalls, categories, items, menus, users, orders and settings; the super admin switches with the Food stall / Book stall buttons in the header.
ALTER TABLE events ADD COLUMN IF NOT EXISTS parent_id INT NULL;
ALTER TABLE events ADD COLUMN IF NOT EXISTS section VARCHAR(8) NOT NULL DEFAULT 'food';
-- Book items: discount in percent (replaces the packing charge there)
ALTER TABLE items ADD COLUMN IF NOT EXISTS discount_pct DECIMAL(5,2) NOT NULL DEFAULT 0;

-- 47. BOOK STALL COMBOS: a menu (one day) can hold combos = several items sold together with a discount in percent.
CREATE TABLE IF NOT EXISTS menu_combos (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  menu_id      INT UNSIGNED NOT NULL,
  name         VARCHAR(100) NOT NULL,
  discount_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
  sort_order   INT NOT NULL DEFAULT 0,
  KEY k_menu (menu_id),
  CONSTRAINT fk_combo_menu FOREIGN KEY (menu_id) REFERENCES menus(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS menu_combo_items (
  combo_id INT UNSIGNED NOT NULL,
  item_id  INT UNSIGNED NOT NULL,
  qty      INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (combo_id, item_id),
  CONSTRAINT fk_combo_item FOREIGN KEY (combo_id) REFERENCES menu_combos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 48. BOOK STALL FREE COUPONS + DISCOUNT DETAILS ON ORDERS.
CREATE TABLE IF NOT EXISTS free_coupons (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id   INT UNSIGNED NOT NULL,
  name       VARCHAR(60) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  KEY k_ev (event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS order_coupons (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id    INT UNSIGNED NOT NULL,
  coupon_id   INT UNSIGNED NULL,
  coupon_name VARCHAR(60) NOT NULL,
  combo_name  VARCHAR(100) NOT NULL DEFAULT '',
  KEY k_order (order_id),
  CONSTRAINT fk_oc_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS list_price DECIMAL(10,2) NULL;
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS discount_pct DECIMAL(5,2) NOT NULL DEFAULT 0;
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS combo_name VARCHAR(100) NULL;

-- 49. BOOK COMBO = GROUP OF ITEMS + "pick N" (any N pieces of the group make one combo at the group discount %).
ALTER TABLE menu_combos ADD COLUMN IF NOT EXISTS pick_count INT UNSIGNED NOT NULL DEFAULT 0;
UPDATE menu_combos c SET c.pick_count = GREATEST(2, COALESCE((SELECT SUM(x.qty) FROM menu_combo_items x WHERE x.combo_id = c.id), 2)) WHERE c.pick_count = 0;

-- 50. SEVERAL SUPER ADMINS PER EVENT, each limited to the Food section, the Book section or both (the main admin sets it).
ALTER TABLE users ADD COLUMN IF NOT EXISTS sections VARCHAR(10) NOT NULL DEFAULT 'both';

-- 51. MAIN ADMIN STAFF: separate page rights for the FOOD stall section (perms) and the BOOK stall section (perms_book). Not set = same as the food pages.
ALTER TABLE main_admins ADD COLUMN IF NOT EXISTS perms_book TEXT NULL;

-- 52. AUDITOR role: counts the real stock of the stalls given to him; partial / full audit; item wise difference with its amount.
ALTER TABLE users MODIFY role ENUM('super_admin','stall_admin','user','seller','cash','stock','fund','auditor') NOT NULL DEFAULT 'user';
CREATE TABLE IF NOT EXISTS auditor_stalls (
  user_id  INT UNSIGNED NOT NULL,
  stall_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id, stall_id),
  KEY k_stall (stall_id),
  CONSTRAINT fk_aus_user  FOREIGN KEY (user_id)  REFERENCES users(id)  ON DELETE CASCADE,
  CONSTRAINT fk_aus_stall FOREIGN KEY (stall_id) REFERENCES stalls(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS audits (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stall_id     INT UNSIGNED NOT NULL,
  event_id     INT UNSIGNED NOT NULL,
  auditor_id   INT UNSIGNED NULL,
  auditor_name VARCHAR(100) NOT NULL DEFAULT '',
  mode         ENUM('partial','full') NOT NULL DEFAULT 'partial',
  audit_date   DATE NOT NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  n_items      INT UNSIGNED NOT NULL DEFAULT 0,
  short_amt    DECIMAL(12,2) NOT NULL DEFAULT 0,
  excess_amt   DECIMAL(12,2) NOT NULL DEFAULT 0,
  KEY k_stall_date (stall_id, audit_date),
  KEY k_auditor (auditor_id),
  CONSTRAINT fk_audit_stall FOREIGN KEY (stall_id) REFERENCES stalls(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS audit_items (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  audit_id    INT UNSIGNED NOT NULL,
  item_id     INT UNSIGNED NULL,
  item_name   VARCHAR(150) NOT NULL,
  price       DECIMAL(10,2) NOT NULL DEFAULT 0,
  system_qty  INT NOT NULL DEFAULT 0,
  counted_qty INT NOT NULL DEFAULT 0,
  KEY k_audit (audit_id),
  CONSTRAINT fk_ai_audit FOREIGN KEY (audit_id) REFERENCES audits(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 53. BOOK COMBO: a count (limit) for each item of a combo group. After this many pieces of the item were sold INSIDE the combo (all Coupon Cashiers of the event, that menu day),
--     the item leaves the combo and is sold at its own item discount. NULL = no limit.
ALTER TABLE menu_combo_items ADD COLUMN IF NOT EXISTS qty_limit INT UNSIGNED NULL;

-- 54. PETTY CASH SUMMARY (date-wise Opening / Inward / Outward / Closing): indexes only, nothing is stored. Every figure is calculated from fund_claims, fund_gives and fund_returns (all already have event_id, stall_id and a date).
ALTER TABLE fund_claims  ADD INDEX IF NOT EXISTS k_ev_created (event_id, created_at);
ALTER TABLE fund_gives   ADD INDEX IF NOT EXISTS k_ev_acc_date (event_id, accepted, give_date, stall_id);
ALTER TABLE fund_returns ADD INDEX IF NOT EXISTS k_ev_stall_date (event_id, stall_id, ret_date);
ALTER TABLE stalls       ADD INDEX IF NOT EXISTS k_stall_event (event_id, type, id);

-- 55. PETTY CASH PROVIDER + GODOWN ADMIN: Food / Book / both (like the Cash Collection user). Every Petty Cash Provider and Godown Admin that exists today keeps working for the Food side only, exactly as now
--     (the column "sections" has the default 'both'); new ones get the section chosen when the Super Admin creates them. Nothing else changes.
UPDATE users SET sections = 'food' WHERE role IN ('fund', 'stock');

-- 56. STOCK ITEM = PARENT OF ITEMS: the Super Admin ticks the items a stock-only item is used for (stock_item_links). When a stall admin orders such a stock item,
--     he enters the quantity PER item ("this stock is for item 2"); that split is kept in stock_order_for and shown as a report on the Stock Items page.
CREATE TABLE IF NOT EXISTS stock_item_links (
  stock_item_id INT UNSIGNED NOT NULL,
  item_id       INT UNSIGNED NOT NULL,
  PRIMARY KEY (stock_item_id, item_id),
  KEY k_item (item_id),
  CONSTRAINT fk_sil_stock FOREIGN KEY (stock_item_id) REFERENCES items(id) ON DELETE CASCADE,
  CONSTRAINT fk_sil_item  FOREIGN KEY (item_id)       REFERENCES items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS stock_order_for (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stock_order_item_id INT UNSIGNED NOT NULL,
  item_id             INT UNSIGNED NULL,
  item_name           VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  qty                 INT UNSIGNED NOT NULL,
  KEY k_soi (stock_order_item_id),
  KEY k_item (item_id),
  CONSTRAINT fk_sof_soi FOREIGN KEY (stock_order_item_id) REFERENCES stock_order_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 57. FIRST ASSIGN of a stock item that is used for items (section 56): the Godown Admin enters the quantity per item, kept here and added to the "Stock used for items" report.
CREATE TABLE IF NOT EXISTS stock_assign_for (
  id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  assign_id INT NOT NULL,
  item_id   INT UNSIGNED NULL,
  item_name VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  qty       INT UNSIGNED NOT NULL,
  KEY k_assign (assign_id),
  KEY k_item (item_id),
  CONSTRAINT fk_saf_assign FOREIGN KEY (assign_id) REFERENCES stock_first_assign(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 58. STOCK ITEM USED PER ITEM (sections 56 / 57): the stock a stall holds of a stock-only item is kept PER item it is used for (stall_stock_for). When a Coupon Cashier sells an item,
--     one piece of its linked stock item (for example a dish) goes down for THAT item only; stock_item_use remembers it so that a refund can give it back.
CREATE TABLE IF NOT EXISTS stall_stock_for (
  stall_id      INT UNSIGNED NOT NULL,
  stock_item_id INT UNSIGNED NOT NULL,
  item_id       INT UNSIGNED NOT NULL,
  qty           INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (stall_id, stock_item_id, item_id),
  KEY k_item (item_id),
  CONSTRAINT fk_ssf_stall FOREIGN KEY (stall_id)      REFERENCES stalls(id) ON DELETE CASCADE,
  CONSTRAINT fk_ssf_stock FOREIGN KEY (stock_item_id) REFERENCES items(id)  ON DELETE CASCADE,
  CONSTRAINT fk_ssf_item  FOREIGN KEY (item_id)       REFERENCES items(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS stock_item_use (
  order_item_id INT UNSIGNED NOT NULL,
  stock_item_id INT UNSIGNED NOT NULL,
  qty           INT UNSIGNED NOT NULL,
  PRIMARY KEY (order_item_id, stock_item_id),
  CONSTRAINT fk_siu_oi FOREIGN KEY (order_item_id) REFERENCES order_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 59. Category ON / OFF and Serving ON / OFF now per stall (Stalls page). Existing event-wide switches are copied to every stall.
ALTER TABLE stall_categories
  ADD COLUMN IF NOT EXISTS cash_on TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN IF NOT EXISTS serving_on TINYINT(1) NOT NULL DEFAULT 1;
UPDATE stall_categories sc JOIN stalls s ON s.id = sc.stall_id JOIN event_settings es ON es.event_id = s.event_id AND es.k = 'cash_cats_off'
   SET sc.cash_on = 0 WHERE FIND_IN_SET(CONVERT(sc.cat_key USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(es.v USING utf8mb4) COLLATE utf8mb4_unicode_ci) > 0;
UPDATE stall_categories sc JOIN stalls s ON s.id = sc.stall_id JOIN event_settings es ON es.event_id = s.event_id AND es.k = 'seller_role_off' AND es.v = '1'
   SET sc.serving_on = 0;
UPDATE stall_categories SET serving_on = 0 WHERE cash_on = 0;

-- 60. A Coupon Cashier can work with MORE THAN ONE Scan & Delivery category of his stall (the first one stays in users.category, the others are listed here)
CREATE TABLE IF NOT EXISTS user_extra_cats (
  user_id INT UNSIGNED NOT NULL,
  cat_key VARCHAR(10)  NOT NULL,
  PRIMARY KEY (user_id, cat_key),
  CONSTRAINT fk_uec_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 61. A cart with items of more than one category is saved as one order PER category; the parts share orders.group_id (= id of the first part).
--     stall_categories.off_pending: the super admin switched a category OFF, but its cash is not collected and tally yet (the OFF is closed from the Stalls page).
ALTER TABLE orders ADD COLUMN IF NOT EXISTS group_id INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE orders ADD INDEX IF NOT EXISTS k_order_group (group_id);
ALTER TABLE stall_categories ADD COLUMN IF NOT EXISTS off_pending TINYINT(1) NOT NULL DEFAULT 0;

-- 62. GODOWN BHET: the Godown Management gives items as Bhet from the godown stock (qty + photo). The godown stock goes down at once.
--     Same as the stall Bhet, kept in its own tables; the super admin sees the records on the Bhet records page (Godown Bhet tab).
CREATE TABLE IF NOT EXISTS godown_bhet_records (
  id INT AUTO_INCREMENT PRIMARY KEY,
  event_id INT NOT NULL,
  created_by INT NOT NULL,
  total_value DECIMAL(12,2) NOT NULL DEFAULT 0,
  photo VARCHAR(80) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_event (event_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS godown_bhet_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  bhet_id INT NOT NULL,
  item_id INT NOT NULL,
  item_name VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  qty INT NOT NULL,
  price DECIMAL(10,2) NOT NULL DEFAULT 0,
  KEY k_bhet (bhet_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 63. Book stall: the Coupon Cashier can GIVE a stock-only item (one that is not linked to any item) with an order. It goes down from the stall stock;
--     this log keeps what was given with which order (it is not shown on the order or the receipt).
CREATE TABLE IF NOT EXISTS order_gives (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  item_id INT NOT NULL,
  qty INT NOT NULL,
  KEY k_order (order_id),
  KEY k_item (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 64. STALL-WISE MENU: a Stall Admin (when the Super Admin switches Settings > Menu time > Menu permission ON) can make the menu of his OWN stall.
--     menus.stall_id = 0 -> the Super Admin's menu (as always); menus.stall_id = a stall id -> the menu of that stall only.
--     One menu per event + category + date + stall (the unique key now includes the stall).
ALTER TABLE menus ADD COLUMN IF NOT EXISTS stall_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER category;
ALTER TABLE menus DROP INDEX IF EXISTS uq_event_cat_menu;
ALTER TABLE menus ADD UNIQUE INDEX IF NOT EXISTS uq_event_cat_menu_stall (event_id, category, menu_date, stall_id);

-- 65. LIVE CHAT + TECHNICAL PERSON: a new role "Technical person" (looks after the stalls picked for him), a sticky LiveChat tab for every user of a stall
--     (Stall Admin, Coupon Cashier, Serving), stall-wise chats for the Super Admin and the Technical person, and an Emergency alarm that rings a siren for the Technical person.
ALTER TABLE users MODIFY role ENUM('super_admin','stall_admin','user','seller','cash','stock','fund','auditor','tech') NOT NULL DEFAULT 'user';
CREATE TABLE IF NOT EXISTS tech_stalls (
  user_id INT UNSIGNED NOT NULL,
  stall_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id, stall_id),
  KEY k_stall (stall_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS chat_messages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stall_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  username VARCHAR(50) NOT NULL,
  role VARCHAR(20) NOT NULL,
  kind ENUM('msg','alarm') NOT NULL DEFAULT 'msg',
  body VARCHAR(1000) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_stall (stall_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS chat_reads (
  user_id INT UNSIGNED NOT NULL,
  stall_id INT UNSIGNED NOT NULL,
  last_id INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, stall_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS chat_alarms (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stall_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  username VARCHAR(50) NOT NULL,
  role VARCHAR(20) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_stall (stall_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS chat_alarm_acks (
  alarm_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  acked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (alarm_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 66. BOOK STALL PROFIT / LOSS REPORT: cost price on an item (optional), and per item the production count, sponsor amount, prediction sponsor amount (+ show Yes/No) typed on the report.
ALTER TABLE items ADD COLUMN IF NOT EXISTS cost_price DECIMAL(10,2) NULL DEFAULT NULL;
ALTER TABLE items ADD COLUMN IF NOT EXISTS pl_production INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE items ADD COLUMN IF NOT EXISTS pl_sponsor DECIMAL(12,2) NULL DEFAULT NULL;
ALTER TABLE items ADD COLUMN IF NOT EXISTS pl_pred DECIMAL(12,2) NULL DEFAULT NULL;
ALTER TABLE items ADD COLUMN IF NOT EXISTS pl_pred_show TINYINT(1) NOT NULL DEFAULT 0;

-- 67. BOOK STALL FREE COUPONS: optional price per coupon.
ALTER TABLE free_coupons ADD COLUMN IF NOT EXISTS price DECIMAL(10,2) NULL DEFAULT NULL;

-- 68. BOOK STALL ITEMS: optional ISBN code next to the barcode (the Coupon Cashier can scan either one).
ALTER TABLE items ADD COLUMN IF NOT EXISTS isbn VARCHAR(60) NULL DEFAULT NULL;

-- 69. BOOK STALL FREE COUPONS: optional item a coupon is given for. A coupon with an item is a DIRECT expense of that item in the Profit / Loss report; without an item it is an INDIRECT expense.
ALTER TABLE free_coupons ADD COLUMN IF NOT EXISTS item_id INT UNSIGNED NULL DEFAULT NULL;

-- 70. BOOK STALL FREE COUPONS: a coupon can be given for MORE THAN ONE item (checklist). The items chosen with section 69 are copied. The price of a coupon given is shared equally between its items in the Profit / Loss report.
CREATE TABLE IF NOT EXISTS free_coupon_items (
  coupon_id INT UNSIGNED NOT NULL,
  item_id   INT UNSIGNED NOT NULL,
  PRIMARY KEY (coupon_id, item_id),
  KEY k_item (item_id),
  CONSTRAINT fk_fci_c FOREIGN KEY (coupon_id) REFERENCES free_coupons(id) ON DELETE CASCADE,
  CONSTRAINT fk_fci_i FOREIGN KEY (item_id)   REFERENCES items(id)        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO free_coupon_items (coupon_id, item_id) SELECT f.id, f.item_id FROM free_coupons f JOIN items i ON i.id = f.item_id WHERE f.item_id IS NOT NULL;

-- 71. The Book section is now called "Satsang Sahitya Store" (was "SMVS Store"): the name of the Book (twin) events is renamed.
UPDATE events SET name = REPLACE(name, 'SMVS Store', 'Satsang Sahitya Store') WHERE section = 'book' AND name LIKE '%SMVS Store';

-- 72. DAMAGE ITEMS: the price of the item is kept with every line of a damage request (so that the price and the total of the request do not change when the item price changes later).
ALTER TABLE damage_return_items ADD COLUMN IF NOT EXISTS price DECIMAL(10,2) NULL DEFAULT NULL;

-- 73. SECURITY: wrong-password log of the logins (the login is refused for 10 minutes after 8 wrong passwords for one username, or 60 from one address)
CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  scope VARCHAR(10) NOT NULL DEFAULT 'user',
  uname VARCHAR(80) NOT NULL,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  ok TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_user (scope, uname, created_at),
  KEY idx_ip (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 74. LIVE CHAT: private chat Super Admin <-> one stall admin (to_user = the stall admin's user id; NULL = the normal stall group chat)
ALTER TABLE chat_messages ADD COLUMN IF NOT EXISTS to_user INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE chat_messages ADD INDEX IF NOT EXISTS k_dm (to_user, id);

-- 75. SUSPECTED COUPONS: an order that nobody came to take is moved to the "Suspected coupons" page (Settings > Menu time); "Revert" makes it a normal order again.
ALTER TABLE orders ADD COLUMN IF NOT EXISTS suspect_off TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS suspect_off_at DATETIME NULL DEFAULT NULL;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS suspect_off_by INT UNSIGNED NULL DEFAULT NULL;


-- 76. GODOWN ON/OFF: a stall admin can add stock straight to his stall for the items that are OFF in the godown (this is the log of those additions)
CREATE TABLE IF NOT EXISTS stall_direct_stock (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  stall_id INT UNSIGNED NOT NULL,
  item_id INT UNSIGNED NOT NULL,
  item_name VARCHAR(150) NOT NULL,
  qty INT NOT NULL,
  added_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_stall (stall_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- 77. GODOWN RESET: leftover stall stock of the items that are not carried forward goes back to the godown at a set time (Settings > Godown reset); log + report
CREATE TABLE IF NOT EXISTS gdr_log (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  day DATE NOT NULL,
  kind ENUM('return','zero') NOT NULL DEFAULT 'return',
  stall_id INT UNSIGNED NULL DEFAULT NULL,
  item_id INT UNSIGNED NOT NULL,
  item_name VARCHAR(150) NOT NULL,
  qty INT NOT NULL,
  given INT NOT NULL DEFAULT 0,
  added INT NOT NULL DEFAULT 0,
  sold INT NOT NULL DEFAULT 0,
  by_user INT UNSIGNED NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ev_day (event_id, day),
  KEY idx_item (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- 78. GODOWN RESET: the stall admin's own added stock that is left at time 2 becomes 0 but does NOT go to the godown (its size is kept in the log)
ALTER TABLE gdr_log ADD COLUMN IF NOT EXISTS own INT NOT NULL DEFAULT 0 AFTER sold;

-- 79. BOOK COMBO: compulsory items. A combo can be "all items compulsory" (all_required) or have single compulsory items (menu_combo_items.required):
--     a combo is formed only when EVERY compulsory item is in the cart. (An item may now be in several combos - the primary key (combo_id, item_id) already allows it.)
ALTER TABLE menu_combos      ADD COLUMN IF NOT EXISTS all_required TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE menu_combo_items ADD COLUMN IF NOT EXISTS required     TINYINT(1) NOT NULL DEFAULT 0;


-- 80. DIRECT COLLECTION MIX (Stalls page): a Stall Admin who is the ONLY admin of 2+ categories that are OFF (direct collection) can have them collected as ONE mixed amount
--     (his direct collection and the cash person's Cash Collection use one field for them). users.direct_mix = 1 on that stall admin = the switch is ON.
ALTER TABLE users ADD COLUMN IF NOT EXISTS direct_mix TINYINT(1) NOT NULL DEFAULT 0;


-- 81. ACTUAL PRICE on an item (optional, typed next to the cost price on the Items page): the Profit / Loss report can be seen on the cost price (as before) or on the actual price.
ALTER TABLE items ADD COLUMN IF NOT EXISTS actual_price DECIMAL(10,2) NULL DEFAULT NULL;


-- 82. REJECT a stock order (Godown admin, Stock orders > Pending): the order gets the status 'rejected' (who / when is kept in dispatched_by / dispatched_at). The stall admin sees it as Rejected.
ALTER TABLE stock_orders MODIFY status ENUM('pending','dispatched','rejected') NOT NULL DEFAULT 'pending';


-- 83. SPEED with many orders in one day (20000 and more): a coupon is found by its code without reading every order, and the reports read only the small index.
--     Only indexes: no data is changed. (After this the old idx_order / idx_item are still there and do no harm.)
ALTER TABLE orders      ADD INDEX IF NOT EXISTS k_order_code (order_code);
ALTER TABLE order_items ADD INDEX IF NOT EXISTS k_oi_report (order_id, item_id, qty, delivered_qty, price, pack_charge);
ALTER TABLE deliveries  ADD INDEX IF NOT EXISTS k_del_report (order_item_id, delivered_at, qty);


-- 84. BOOK COMBO: the item sequence. The items of a combo are shown to the Coupon Cashier in the order in which the Super Admin ticked them (1, 2, 3 ...).
--     A combo saved before this has 0 = the sequence of its menu, until the menu is saved again.
ALTER TABLE menu_combo_items ADD COLUMN IF NOT EXISTS sort_order INT UNSIGNED NOT NULL DEFAULT 0;


-- 85. DELIVERY RECORD: every delivery of a Serving keeps HOW it was made (via: scan / code = typed code / list) and from WHICH phone (device). Older deliveries stay empty.
ALTER TABLE deliveries ADD COLUMN IF NOT EXISTS via VARCHAR(4) NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS device VARCHAR(20) NULL DEFAULT NULL;


-- 86. BOOK COMBO: "Select all button" Yes / No. Yes (1) = the Coupon Cashier page shows a round button on this combo that takes all its books with one tap. Every combo starts with No (0).
ALTER TABLE menu_combos ADD COLUMN IF NOT EXISTS select_all TINYINT(1) NOT NULL DEFAULT 0;


-- 87. BOM + RECIPE: a category can be created with the order system "BOM" (raw materials). Its items are kept in bom_items (barcode, name, cost price, scale, alternative scale) and are used ONLY in recipes.
--     alt_factor: 1 unit of the scale = alt_factor units of the alternative scale (1 litre = 0.91 kg). recipes: one recipe per normal item; recipe_items: ONE main item (is_main = 1) and the sub items, qty in the item's final scale.
CREATE TABLE IF NOT EXISTS bom_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  cat_key VARCHAR(20) NOT NULL,
  barcode VARCHAR(60) NOT NULL,
  name VARCHAR(150) NOT NULL,
  cost_price DECIMAL(10,2) NULL DEFAULT NULL,
  unit VARCHAR(5) NOT NULL DEFAULT 'kg',
  alt_unit VARCHAR(5) NULL DEFAULT NULL,
  alt_factor DECIMAL(12,4) NULL DEFAULT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY u_bom_code (event_id, barcode),
  KEY k_bom_cat (event_id, cat_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS recipes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  item_id INT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL DEFAULT NULL,
  UNIQUE KEY u_recipe_item (item_id),
  KEY k_recipe_event (event_id),
  CONSTRAINT fk_rcp_item FOREIGN KEY (item_id) REFERENCES items (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS recipe_items (
  recipe_id INT UNSIGNED NOT NULL,
  bom_item_id INT UNSIGNED NOT NULL,
  is_main TINYINT(1) NOT NULL DEFAULT 0,
  qty DECIMAL(12,4) NOT NULL,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (recipe_id, bom_item_id),
  CONSTRAINT fk_rcpi_recipe FOREIGN KEY (recipe_id) REFERENCES recipes (id) ON DELETE CASCADE,
  CONSTRAINT fk_rcpi_bom FOREIGN KEY (bom_item_id) REFERENCES bom_items (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- 88. MANUFACTURE ORDERS: two new roles (maker = Manufacturer, mgodown = Raw Material Godown Admin) and their orders. Settings > Other setting switches the Godown Admin's page "Manufacture order" ON / OFF.
--     mfg_orders: kind 'order' (Godown Admin -> Manufacturer) or 'separate' (Manufacturer's own order of BOM items). mfg_order_items.qty = the MAIN item of the recipe. mfg_needs = the raw items of an accepted order (kept, a later recipe change does not touch them).
--     mfg_dispatches: one row per Dispatch of the Raw Material Godown Admin; the orders of it get dispatch_id. recipes.est_qty = estimated production of the recipe (optional).
ALTER TABLE users MODIFY role ENUM('super_admin','stall_admin','user','seller','cash','stock','fund','auditor','tech','maker','mgodown') NOT NULL DEFAULT 'user';
ALTER TABLE recipes ADD COLUMN IF NOT EXISTS est_qty DECIMAL(12,4) NULL DEFAULT NULL;
CREATE TABLE IF NOT EXISTS mfg_orders (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  kind VARCHAR(10) NOT NULL DEFAULT 'order',
  status VARCHAR(10) NOT NULL DEFAULT 'pending',
  created_by INT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_by INT UNSIGNED NULL DEFAULT NULL,
  decided_at DATETIME NULL DEFAULT NULL,
  dispatch_id INT UNSIGNED NULL DEFAULT NULL,
  KEY k_mfg_open (event_id, status, dispatch_id),
  KEY k_mfg_disp (dispatch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS mfg_order_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id INT UNSIGNED NOT NULL,
  item_id INT UNSIGNED NULL DEFAULT NULL,
  bom_item_id INT UNSIGNED NULL DEFAULT NULL,
  item_name VARCHAR(150) NOT NULL,
  unit VARCHAR(5) NOT NULL DEFAULT 'kg',
  req_qty DECIMAL(12,4) NOT NULL,
  qty DECIMAL(12,4) NOT NULL,
  CONSTRAINT fk_mfgi_order FOREIGN KEY (order_id) REFERENCES mfg_orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS mfg_needs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id INT UNSIGNED NOT NULL,
  line_id INT UNSIGNED NOT NULL,
  bom_item_id INT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  unit VARCHAR(5) NOT NULL DEFAULT 'kg',
  qty DECIMAL(14,4) NOT NULL,
  CONSTRAINT fk_mfgn_order FOREIGN KEY (order_id) REFERENCES mfg_orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS mfg_dispatches (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_mfgd_event (event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- 89. RECIPE: the same BOM item can be in a recipe more than once (its own quantity each time), and a recipe can be made with other recipes (sub_recipe_id; its qty = the main item of that recipe).
ALTER TABLE recipe_items ADD KEY IF NOT EXISTS k_rcpi_recipe (recipe_id);
ALTER TABLE recipe_items ADD COLUMN IF NOT EXISTS id INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST, DROP PRIMARY KEY, ADD PRIMARY KEY (id);
ALTER TABLE recipe_items MODIFY bom_item_id INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE recipe_items ADD COLUMN IF NOT EXISTS sub_recipe_id INT UNSIGNED NULL DEFAULT NULL AFTER bom_item_id;
ALTER TABLE recipe_items ADD KEY IF NOT EXISTS k_rcpi_sub (sub_recipe_id);


-- 90. RAW MATERIAL STOCK (Raw Material Godown Admin): bom_items.stock (in the item's final scale) and remind_qty (stock equal or below = the item is on the page "Arrival purchase"); mfg_stock_log = every change of the stock (+ added, - dispatched).
--     mfg_dispatch_items: ordered (need_qty) and really sent (qty) quantity of every item of a dispatch. mfg_orders.reject_by / reject_at: rejected by the Raw Material Godown Admin after the Manufacturer accepted.
ALTER TABLE bom_items ADD COLUMN IF NOT EXISTS stock DECIMAL(14,3) NOT NULL DEFAULT 0;
ALTER TABLE bom_items ADD COLUMN IF NOT EXISTS remind_qty DECIMAL(14,3) NULL DEFAULT NULL;
ALTER TABLE mfg_orders ADD COLUMN IF NOT EXISTS reject_by INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE mfg_orders ADD COLUMN IF NOT EXISTS reject_at DATETIME NULL DEFAULT NULL;
CREATE TABLE IF NOT EXISTS mfg_dispatch_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  dispatch_id INT UNSIGNED NOT NULL,
  bom_item_id INT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  unit VARCHAR(5) NOT NULL DEFAULT 'kg',
  need_qty DECIMAL(14,4) NOT NULL,
  qty DECIMAL(14,4) NOT NULL,
  KEY k_mfgdi_disp (dispatch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS mfg_stock_log (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  bom_item_id INT UNSIGNED NOT NULL,
  qty DECIMAL(14,3) NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  dispatch_id INT UNSIGNED NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_mfgsl_event (event_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 91. RAW MATERIAL STOCK REPORT (first in first out): purchase price of 1 unit (the item's final scale) of every stock entry. Entries made before this get the cost price of their BOM item.
ALTER TABLE mfg_stock_log ADD COLUMN IF NOT EXISTS cost_price DECIMAL(14,4) NULL DEFAULT NULL;
UPDATE mfg_stock_log l JOIN bom_items b ON b.id = l.bom_item_id SET l.cost_price = b.cost_price / CASE WHEN COALESCE(b.alt_unit, '') <> '' AND b.alt_factor > 0 THEN b.alt_factor ELSE 1 END WHERE l.cost_price IS NULL AND l.qty > 0 AND b.cost_price IS NOT NULL;

-- 92. MANUFACTURE ORDERS: the estimated production of every item is kept in the order (a later change of the recipe does not change old orders).
ALTER TABLE mfg_order_items ADD COLUMN IF NOT EXISTS est_qty DECIMAL(14,4) NULL DEFAULT NULL;

-- 93. PARTIAL ACCEPT of the Raw Material Godown Admin: mfg_needs.sent_qty = quantity already accepted (null = none, or an order from before), the rest of the order stays open. mfg_dispatches.is_partial: 1 = Partial accept, 0 = Full accept.
--     mfg_dispatch_orders: the orders of every dispatch (one order can be in several); mfg_orders.dispatch_id = the dispatch that finished it.
ALTER TABLE mfg_needs ADD COLUMN IF NOT EXISTS sent_qty DECIMAL(14,4) NULL DEFAULT NULL;
ALTER TABLE mfg_dispatches ADD COLUMN IF NOT EXISTS is_partial TINYINT(1) NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS mfg_dispatch_orders (
  dispatch_id INT UNSIGNED NOT NULL,
  order_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (dispatch_id, order_id),
  KEY k_mfgdo_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT IGNORE INTO mfg_dispatch_orders (dispatch_id, order_id) SELECT dispatch_id, id FROM mfg_orders WHERE dispatch_id IS NOT NULL;

-- 94. PARTIAL / FULL ACCEPT for every raw item separately: is_closed = 1 when the item of this order was finished with Full accept (what was not sent will not be sent any more).
ALTER TABLE mfg_needs ADD COLUMN IF NOT EXISTS is_closed TINYINT(1) NOT NULL DEFAULT 0;
UPDATE mfg_needs n JOIN mfg_orders o ON o.id = n.order_id SET n.is_closed = 1 WHERE o.dispatch_id IS NOT NULL AND n.is_closed = 0;

-- 95. INTERNAL GODOWN of the Manufacturer: mfg_internal = his own stock per raw item, mfg_internal_log = every movement (+ extra that was sent, - used because less was sent with Full accept).
--     mfg_needs.int_qty: + = this order got it from the internal godown, - = extra of this order that went into it.
CREATE TABLE IF NOT EXISTS mfg_internal (
  maker_id INT UNSIGNED NOT NULL,
  bom_item_id INT UNSIGNED NOT NULL,
  event_id INT UNSIGNED NOT NULL,
  stock DECIMAL(14,4) NOT NULL DEFAULT 0,
  PRIMARY KEY (maker_id, bom_item_id),
  KEY k_mfgin_event (event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS mfg_internal_log (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  maker_id INT UNSIGNED NOT NULL,
  bom_item_id INT UNSIGNED NOT NULL,
  qty DECIMAL(14,4) NOT NULL,
  order_id INT UNSIGNED NOT NULL,
  dispatch_id INT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_mfginl_maker (event_id, maker_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
ALTER TABLE mfg_needs ADD COLUMN IF NOT EXISTS int_qty DECIMAL(14,4) NOT NULL DEFAULT 0;

-- 96. PACKAGING: new role packer (Packaging Admin). mfg_orders.packing_at = the Manufacturer pressed "Proceed to packing"; mfg_packs = packet size (gram / ml / pieces) x packets of every order line.
ALTER TABLE users MODIFY role ENUM('super_admin','stall_admin','user','seller','cash','stock','fund','auditor','tech','maker','mgodown','packer') NOT NULL DEFAULT 'user';
ALTER TABLE mfg_orders ADD COLUMN IF NOT EXISTS packing_at DATETIME NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS packing_by INT UNSIGNED NULL DEFAULT NULL;
CREATE TABLE IF NOT EXISTS mfg_packs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id INT UNSIGNED NOT NULL,
  line_id INT UNSIGNED NOT NULL,
  size DECIMAL(12,3) NOT NULL,
  packets INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_mfgpk_order (order_id, line_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 97. PACKAGING -> GODOWN STOCK: mfg_packs.item_id = the item (barcode) that was packed. Saving the packing adds its packets to the godown stock of that item.
ALTER TABLE mfg_packs ADD COLUMN IF NOT EXISTS item_id INT UNSIGNED NULL DEFAULT NULL AFTER line_id;

-- 98. PACKAGING shows the stock updates of the Super Admin: mfg_packs.adj = how much of the packets came from changing the godown stock on the Items page (packets = packed + adj). It never changes the stock.
ALTER TABLE mfg_packs ADD COLUMN IF NOT EXISTS adj INT NOT NULL DEFAULT 0 AFTER packets, ADD INDEX IF NOT EXISTS k_mfgpk_item (item_id);


-- 99. COUNTRIES + SALE PRICE PER COUNTRY (Settings > Countries & sale price): countries = name + currency of the main event (Food + Book share them); the first one (is_default = 1, made by itself) uses items.price as always.
--     stalls.country_id = country of the stall (NULL = the first country), chosen in the form of its Stall Admin. item_prices = price and packing charge of an item in every other country (no row = not decided, it can not be sold there).
CREATE TABLE IF NOT EXISTS countries (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  name VARCHAR(60) NOT NULL,
  currency VARCHAR(8) NOT NULL,
  is_default TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY u_country (event_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS item_prices (
  item_id INT UNSIGNED NOT NULL,
  country_id INT UNSIGNED NOT NULL,
  price DECIMAL(10,2) NOT NULL DEFAULT 0,
  pack_charge DECIMAL(10,2) NOT NULL DEFAULT 0,
  PRIMARY KEY (item_id, country_id),
  KEY k_ip_country (country_id),
  CONSTRAINT fk_ip_item FOREIGN KEY (item_id) REFERENCES items (id) ON DELETE CASCADE,
  CONSTRAINT fk_ip_country FOREIGN KEY (country_id) REFERENCES countries (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
ALTER TABLE stalls ADD COLUMN IF NOT EXISTS country_id INT UNSIGNED NULL DEFAULT NULL;

-- 100. KITCHEN PERSON + TABLE NUMBER: new role kitchen. stalls.kitchen_on = Kitchen person Yes in the Stall Admin form; a new coupon then goes to the kitchen first (orders.kitchen 1 = in preparation, 2 = ready) and the Serving can deliver it when it is ready.
--      stalls.table_on (Settings page of the stall admin) = the Coupon Cashier types a table number (orders.table_no). kprint = the kitchen slip was printed automatically. kitchen_tick = change counter for the Serving pages.
ALTER TABLE users MODIFY role ENUM('super_admin','stall_admin','user','seller','cash','stock','fund','auditor','tech','maker','mgodown','packer','kitchen') NOT NULL DEFAULT 'user';
ALTER TABLE stalls ADD COLUMN IF NOT EXISTS kitchen_on TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS table_on TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS kitchen_tick INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS kitchen TINYINT NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS ready_at DATETIME NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS ready_by INT UNSIGNED NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS kprint TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS table_no VARCHAR(4) NULL DEFAULT NULL, ADD INDEX IF NOT EXISTS k_ord_kitchen (stall_id, kitchen, created_at);

-- 101. ORDER PERSON (tables): new role waiter = Order person. stalls.order_on = Order person Yes in the Stall Admin form (only with Kitchen person Yes). He adds items to a table (dine_bills = one bill of a table, dine_rounds = one press of Add = one kitchen ticket, dine_lines = its items, spice 1 low 2 medium 3 high);
--      Complete sends the bill to the Coupon Cashier; when it is paid a normal order is made (orders.bill_id). dine_bills.status: 1 open, 2 waits for payment, 3 paid, 4 cancelled. dine_rounds.state: 1 in preparation, 2 ready.
ALTER TABLE users MODIFY role ENUM('super_admin','stall_admin','user','seller','cash','stock','fund','auditor','tech','maker','mgodown','packer','kitchen','waiter') NOT NULL DEFAULT 'user';
ALTER TABLE stalls ADD COLUMN IF NOT EXISTS order_on TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE orders MODIFY table_no VARCHAR(20) NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS bill_id INT UNSIGNED NULL DEFAULT NULL;
CREATE TABLE IF NOT EXISTS dine_tables (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stall_id INT UNSIGNED NOT NULL,
  name VARCHAR(20) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by INT UNSIGNED NULL DEFAULT NULL,
  UNIQUE KEY u_dine_table (stall_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS dine_bills (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stall_id INT UNSIGNED NOT NULL,
  table_id INT UNSIGNED NOT NULL,
  table_name VARCHAR(20) NOT NULL,
  status TINYINT NOT NULL DEFAULT 1,
  opened_by INT UNSIGNED NOT NULL,
  opened_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  completed_at DATETIME NULL DEFAULT NULL,
  paid_by INT UNSIGNED NULL DEFAULT NULL,
  paid_at DATETIME NULL DEFAULT NULL,
  order_id INT UNSIGNED NULL DEFAULT NULL,
  KEY k_db_stall (stall_id, status),
  KEY k_db_table (table_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS dine_rounds (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bill_id INT UNSIGNED NOT NULL,
  stall_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  rid VARCHAR(64) NOT NULL,
  state TINYINT NOT NULL DEFAULT 1,
  kprint TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ready_at DATETIME NULL DEFAULT NULL,
  ready_by INT UNSIGNED NULL DEFAULT NULL,
  UNIQUE KEY u_dr_rid (user_id, rid),
  KEY k_dr_stall (stall_id, state, created_at),
  KEY k_dr_bill (bill_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS dine_lines (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bill_id INT UNSIGNED NOT NULL,
  round_id INT UNSIGNED NOT NULL,
  item_id INT UNSIGNED NOT NULL,
  item_name VARCHAR(255) NOT NULL,
  category VARCHAR(50) NOT NULL,
  price DECIMAL(10,2) NOT NULL,
  weight DECIMAL(10,2) NOT NULL DEFAULT 0,
  qty INT UNSIGNED NOT NULL,
  spice TINYINT NULL DEFAULT NULL,
  KEY k_dl_bill (bill_id),
  KEY k_dl_round (round_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 102. KITCHEN REJECTS an item of a table: dine_lines.rejected_at / rejected_by. A rejected item is not in the bill and its stock comes back; the Order person sees it as rejected.
ALTER TABLE dine_lines ADD COLUMN IF NOT EXISTS rejected_at DATETIME NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS rejected_by INT UNSIGNED NULL DEFAULT NULL;

-- 103. COUNT + NOTE of the Godown Admin: mfg_order_items.want_packets (Direct packaging: how many packets he wants, NULL = not typed) and note (Direct packaging + Manufacture order), shown to the Packaging Admin with the order.
ALTER TABLE mfg_order_items ADD COLUMN IF NOT EXISTS want_packets INT UNSIGNED NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS note VARCHAR(300) NULL DEFAULT NULL;

-- 104. (not needed any more, section 105 replaced it)

-- 105. DIRECT PACKAGING takes packets out of the godown stock to pack them again: mfg_order_items.out_qty = pieces taken, out_weight = grams of one piece at that moment. Loose = out_qty x out_weight in kg. Cancel / Reject bring the pieces back.
ALTER TABLE mfg_order_items ADD COLUMN IF NOT EXISTS out_qty INT UNSIGNED NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS out_weight DECIMAL(10,2) NULL DEFAULT NULL;

-- 106. MULTI PRICE: items.multi_price = the tick "Multi price" on the Items page. item_multi_prices = the other sale prices of such an item (the first one stays in items.price / item_prices); country_id 0 = the first country. Typed on Define sale price, picked by the Coupon Cashier / Order person. Needs section 99.
ALTER TABLE items ADD COLUMN IF NOT EXISTS multi_price TINYINT(1) NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS item_multi_prices (
  item_id INT UNSIGNED NOT NULL,
  country_id INT UNSIGNED NOT NULL DEFAULT 0,
  price DECIMAL(10,2) NOT NULL,
  sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (item_id, country_id, price),
  CONSTRAINT fk_imp_item FOREIGN KEY (item_id) REFERENCES items (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 107. GODOWN STOCK REPORT (Godown Admin > Reports): godown_log = every change of the godown stock (items.warehouse_stock) from now on. kind: in = added / returned, out = sent, start = the day the history begins.
CREATE TABLE IF NOT EXISTS godown_log (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  item_id INT UNSIGNED NOT NULL DEFAULT 0,
  qty INT NOT NULL DEFAULT 0,
  kind VARCHAR(6) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_gl (event_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT INTO godown_log (event_id, kind) SELECT e.id, 'start' FROM events e WHERE NOT EXISTS (SELECT 1 FROM godown_log g WHERE g.event_id = e.id);

-- 108. GODOWN ADMIN: POS and USE FOR GODOWN (kind = pos / use). Items sold or used from the godown stock; the Super Admin sees them in Records. payment is NULL for a use. Not part of the stall orders.
CREATE TABLE IF NOT EXISTS godown_sales (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  kind VARCHAR(6) NOT NULL,
  code VARCHAR(12) NOT NULL,
  payment VARCHAR(10) NULL DEFAULT NULL,
  total_qty INT UNSIGNED NOT NULL DEFAULT 0,
  total_weight DECIMAL(12,2) NOT NULL DEFAULT 0,
  total_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_gs (event_id, code),
  KEY idx_gs (event_id, kind, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS godown_sale_items (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  sale_id INT UNSIGNED NOT NULL,
  item_id INT UNSIGNED NOT NULL,
  item_name VARCHAR(150) NOT NULL,
  price DECIMAL(10,2) NOT NULL DEFAULT 0,
  list_price DECIMAL(10,2) NOT NULL DEFAULT 0,
  discount_pct DECIMAL(5,2) NOT NULL DEFAULT 0,
  pack_charge DECIMAL(10,2) NOT NULL DEFAULT 0,
  weight DECIMAL(10,2) NOT NULL DEFAULT 0,
  qty INT UNSIGNED NOT NULL,
  KEY idx_gsi (sale_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 109. RAW MATERIAL GODOWN ADMIN: MATERIAL USE and DAMAGE RETURN (kind = use / damage). An entry leaves the raw material stock at once, without approval. mfg_stock_log.entry_id = the entry that took the stock.
CREATE TABLE IF NOT EXISTS raw_entries (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_id INT UNSIGNED NOT NULL,
  kind VARCHAR(6) NOT NULL,
  note VARCHAR(300) NULL DEFAULT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_re (event_id, kind, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS raw_entry_items (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  entry_id INT UNSIGNED NOT NULL,
  bom_item_id INT UNSIGNED NOT NULL,
  barcode VARCHAR(60) NOT NULL,
  name VARCHAR(150) NOT NULL,
  unit VARCHAR(5) NOT NULL,
  qty DECIMAL(14,3) NOT NULL,
  cost_price DECIMAL(14,4) NULL DEFAULT NULL,
  KEY idx_rei (entry_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
ALTER TABLE mfg_stock_log ADD COLUMN IF NOT EXISTS entry_id INT UNSIGNED NULL DEFAULT NULL;

-- 110. KITCHEN PER ITEM + ITEM NUMBER (Menu page of the stall admin, stalls with Kitchen person Yes). stall_items.kt_off 1 = the item does not go to the kitchen, the Serving gives it at once. stall_items.kt_num 1 = every order of the item gets a number,
--      1, 2, 3 ... per stall and item, from 1 again every business day (kt_num_day, kt_num_last). order_items.kt_off / kt_no = what was valid for this order line.
ALTER TABLE stall_items ADD COLUMN IF NOT EXISTS kt_off TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS kt_num TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS kt_num_day DATE NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS kt_num_last INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS kt_off TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS kt_no INT UNSIGNED NULL DEFAULT NULL;

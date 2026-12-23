<?php
// ---- Database settings (change these for your server) ----
define('DB_HOST', 'localhost');
define('DB_NAME', 'order_management');
define('DB_USER', 'root');
define('DB_PASS', '');

define('APP_NAME', 'Bhakti Food Zone');   // fallback; the real name is 'app.name' in lang/*.php
define('APP_TZ', 'Asia/Kolkata');
define('CURRENCY', '₹');

// When the remaining stock is this much or less, the "Only N left" low-stock warning is shown
define('LOW_STOCK', 5);

// Default language when the user has not chosen one: gu (Gujarati), hi (Hindi) or en (English)
define('DEFAULT_LANG', 'gu');

// ---- Cash collection rounds ----
// Round start hours (24h clock): 5 PM, 7 PM, 9 PM. A round opens exactly at its start time and closes exactly when the next one starts;
// the last round closes when the business day ends (DAY_ROLLOVER_HOUR on the next morning).
define('ROUND_STARTS', [17, 19, 21]);
// The business day changes at this hour (so entries made after midnight still belong to the same day).
// This is only the DEFAULT: the super admin can change it in Settings > Menu time (setting day_rollover_hour); bootstrap.php then defines DAY_ROLLOVER_HOUR.
// The nightly password reset has its own time (Settings > Password protection), by default the same hour.
define('DAY_ROLLOVER_DEFAULT', 2);

// ---- E-mail (used when an event is deleted: backup + verification code) ----
// You normally do NOT need this: set the e-mail sending in the app (main panel > E-mail setup); it is saved in the database and moves with it to any hosting.
// (Optional fallback for an SMTP account if nothing is saved in the app:)
// define('SMTP_HOST', 'smtp.gmail.com'); define('SMTP_PORT', 587); define('SMTP_SECURE', 'tls');   // 'tls' = STARTTLS, 'ssl' = port 465
// define('SMTP_USER', 'your-address@gmail.com'); define('SMTP_PASS', 'your app password'); define('MAIL_FROM', 'your-address@gmail.com');

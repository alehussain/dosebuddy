<?php
// Copy to config.php on your PHP/cPanel hosting and fill in real values.
// Never commit config.php to GitHub.
define('DB_DRIVER', 'mysql');                 // 'sqlite' = local demo only
define('DB_HOST', 'localhost');
define('DB_PORT', '3306');                    // change to 3307 if XAMPP MySQL uses port 3307
define('DB_NAME', 'youruser_dosebuddy');
define('DB_USER', 'youruser_dosebuddy');
define('DB_PASS', 'CHANGE_ME');
define('APP_URL', 'https://example.com/index.php'); // used in email links
define('MAIL_ENABLED', true);                 // false = links shown on screen (demo)
define('MAIL_FROM', 'no-reply@example.com');  // cPanel: create this mailbox first (Email Accounts)

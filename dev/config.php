<?php
// Local test copy only. These logins and keys are used nowhere else.
define( 'YOURLS_DB_USER', 'yourls' );
define( 'YOURLS_DB_PASS', 'yourls' );
define( 'YOURLS_DB_NAME', 'yourls' );
define( 'YOURLS_DB_HOST', 'db' );
define( 'YOURLS_DB_PREFIX', 'yourls_' );

define( 'YOURLS_SITE', getenv( 'SITE_URL' ) );
define( 'YOURLS_HOURS_OFFSET', 0 );
define( 'YOURLS_LANG', '' );
define( 'YOURLS_UNIQUE_URLS', true );
define( 'YOURLS_PRIVATE', true );
define( 'YOURLS_COOKIEKEY', 'local-test-copy-not-a-secret-0123456789' );
define( 'YOURLS_NO_HASH_PASSWORD', true );
$yourls_user_passwords = [ 'admin@example.com' => 'letmein123' ];

define( 'YOURLS_URL_CONVERT', 36 );
define( 'YOURLS_DEBUG', true );
$yourls_reserved_URL = [];

define( 'GAVTAYLOR_IMAGE_UPLOADER_DIR', '/var/www/yourls/i/ul' );
define( 'GAVTAYLOR_IMAGE_UPLOADER_URL', YOURLS_SITE . '/i' );
define( 'GAVTAYLOR_IMAGE_UPLOADER_MAX_MB', 10 );

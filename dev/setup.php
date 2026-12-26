<?php
// Creates YOURLS's tables, then turns the plugin on. Run as two steps, as YOURLS doesn't
// load plugins while it is installing.
$_SERVER += [ 'REQUEST_URI' => '/', 'HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1' ];

if ( $argv[1] === 'install' ) {
    define( 'YOURLS_ADMIN', true );
    define( 'YOURLS_INSTALLING', true );
    require '/var/www/yourls/includes/load-yourls.php';
    if ( !yourls_is_installed() ) {
        $result = yourls_create_sql_tables();
        exit( empty( $result['error'] ) ? 0 : 1 );
    }
} else {
    require '/var/www/yourls/includes/load-yourls.php';
    $plugin = 'yourls-image-uploader/plugin.php';
    if ( !yourls_is_active_plugin( $plugin ) ) {
        $result = yourls_activate_plugin( $plugin );
        if ( $result !== true ) {
            fwrite( STDERR, strip_tags( $result ) . "\n" );
            exit( 1 );
        }
    }
}

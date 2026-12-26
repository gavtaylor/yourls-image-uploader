<?php
/*
Plugin Name: Image Uploader
Plugin URI: https://github.com/gavtaylor/yourls-image-uploader
Description: Paste, drop or choose an image on an admin page, and share its address or a short link to it.
Version: 0.1.3
Author: Gavin Taylor
Author URI: https://gavtaylor.uk
*/

if ( !defined( 'YOURLS_ABSPATH' ) ) die();

// Everything here is prefixed gavtaylor_image_uploader_ (gavtaylor-iu- in HTML), so it
// can't clash with YOURLS or another plugin.
const GAVTAYLOR_IMAGE_UPLOADER_VERSION  = '0.1.3';
const GAVTAYLOR_IMAGE_UPLOADER_PAGE     = 'gavtaylor_image_uploader';
const GAVTAYLOR_IMAGE_UPLOADER_DOMAIN   = 'gavtaylor_image_uploader'; // for translations
const GAVTAYLOR_IMAGE_UPLOADER_PER_PAGE = 24;
const GAVTAYLOR_IMAGE_UPLOADER_TYPES    = [ 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif' ];

yourls_add_action( 'plugins_loaded', 'gavtaylor_image_uploader_init' );
yourls_add_action( 'load-' . GAVTAYLOR_IMAGE_UPLOADER_PAGE, 'gavtaylor_image_uploader_handle_request' );
yourls_add_action( 'html_head_meta', 'gavtaylor_image_uploader_head_meta' );
yourls_add_action( 'html_head', 'gavtaylor_image_uploader_head' );

/** Settings, each of which can be defined in user/config.php. */
function gavtaylor_image_uploader_init() {
    if ( !defined( 'GAVTAYLOR_IMAGE_UPLOADER_DIR' ) ) {
        define( 'GAVTAYLOR_IMAGE_UPLOADER_DIR', YOURLS_ABSPATH . '/uploads' );
    }
    if ( !defined( 'GAVTAYLOR_IMAGE_UPLOADER_URL' ) ) {
        define( 'GAVTAYLOR_IMAGE_UPLOADER_URL', yourls_get_yourls_site() . '/uploads' );
    }
    if ( !defined( 'GAVTAYLOR_IMAGE_UPLOADER_MAX_MB' ) ) {
        define( 'GAVTAYLOR_IMAGE_UPLOADER_MAX_MB', 10 );
    }

    yourls_load_custom_textdomain( GAVTAYLOR_IMAGE_UPLOADER_DOMAIN, __DIR__ . '/languages' );
    yourls_register_plugin_page(
        GAVTAYLOR_IMAGE_UPLOADER_PAGE,
        yourls__( 'Images', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
        'gavtaylor_image_uploader_page'
    );
}

// ---------------------------------------------------------------------------
// Requests
// ---------------------------------------------------------------------------

/** Runs before YOURLS prints anything, so a POST can be answered with JSON. */
function gavtaylor_image_uploader_handle_request() {
    // YOURLS leaves its admin pages open to everyone when YOURLS_PRIVATE is off.
    if ( !defined( 'YOURLS_USER' ) ) {
        yourls_die(
            yourls__( 'You need to be logged in to use this page.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
            yourls__( 'Not allowed', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
            403
        );
    }

    if ( $_SERVER['REQUEST_METHOD'] !== 'POST' ) {
        return;
    }

    // PHP throws away the whole form, nonce included, when it is over post_max_size.
    if ( !$_POST && (int) ( $_SERVER['CONTENT_LENGTH'] ?? 0 ) > 0 ) {
        gavtaylor_image_uploader_fail( 413, gavtaylor_image_uploader_too_big_message() );
    }

    switch ( gavtaylor_image_uploader_post( 'do' ) ) {
        case 'upload':
            gavtaylor_image_uploader_check_nonce( 'upload' );
            gavtaylor_image_uploader_upload();
            break;
        case 'delete':
            gavtaylor_image_uploader_check_nonce( 'delete' );
            gavtaylor_image_uploader_delete();
            break;
        case 'link':
            gavtaylor_image_uploader_check_nonce( 'link' );
            gavtaylor_image_uploader_link();
            break;
        default:
            gavtaylor_image_uploader_fail( 400, yourls__( 'Unknown request.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ) );
    }
}

function gavtaylor_image_uploader_upload() {
    $file  = $_FILES['image'] ?? [];
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;

    if ( $error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE ) {
        gavtaylor_image_uploader_fail( 413, gavtaylor_image_uploader_too_big_message() );
    }
    if ( $error !== UPLOAD_ERR_OK || !is_uploaded_file( $file['tmp_name'] ) ) {
        gavtaylor_image_uploader_fail( 422, yourls__( 'No image was received. Try again.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ) );
    }
    if ( filesize( $file['tmp_name'] ) > gavtaylor_image_uploader_max_bytes() ) {
        gavtaylor_image_uploader_fail( 413, gavtaylor_image_uploader_too_big_message() );
    }

    // The type comes from the content. The name and type the browser sent are never used.
    $size      = @getimagesize( $file['tmp_name'] );
    $extension = GAVTAYLOR_IMAGE_UPLOADER_TYPES[ $size['mime'] ?? '' ] ?? null;
    if ( !$extension ) {
        gavtaylor_image_uploader_fail( 422, yourls__( 'Only PNG, JPEG and GIF images can be uploaded.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ) );
    }

    $name = gavtaylor_image_uploader_random_name() . '.' . $extension;
    $path = GAVTAYLOR_IMAGE_UPLOADER_DIR . '/' . $name;
    // copy(), not move_uploaded_file(): a moved file keeps the temporary folder's
    // permissions, where a new one takes the image folder's (default ACLs included).
    if ( !@copy( $file['tmp_name'], $path ) ) {
        if ( is_file( $path ) ) {
            @unlink( $path );
        }
        gavtaylor_image_uploader_fail( 500, yourls__( 'The image could not be saved.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ) );
    }

    $warning = '';
    if ( gavtaylor_image_uploader_post( 'shorten' ) === '1' ) {
        $warning = gavtaylor_image_uploader_create_link( $name );
    }

    gavtaylor_image_uploader_respond( [
        'name'    => $name,
        'warning' => $warning,
        'html'    => gavtaylor_image_uploader_card( $name, gavtaylor_image_uploader_links()[ $name ] ?? [] ),
    ] );
}

function gavtaylor_image_uploader_delete() {
    $name  = gavtaylor_image_uploader_posted_image();
    $links = gavtaylor_image_uploader_links()[ $name ] ?? [];

    if ( !@unlink( GAVTAYLOR_IMAGE_UPLOADER_DIR . '/' . $name ) ) {
        gavtaylor_image_uploader_fail( 500, yourls__( 'The image could not be deleted.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ) );
    }
    foreach ( $links as $link ) {
        yourls_delete_link_by_keyword( $link->keyword );
    }

    gavtaylor_image_uploader_respond( [ 'name' => $name ] );
}

function gavtaylor_image_uploader_link() {
    $name  = gavtaylor_image_uploader_posted_image();
    $links = gavtaylor_image_uploader_links()[ $name ] ?? [];

    if ( !$links ) {
        $error = gavtaylor_image_uploader_create_link( $name );
        if ( $error ) {
            gavtaylor_image_uploader_fail( 500, $error );
        }
        $links = gavtaylor_image_uploader_links()[ $name ] ?? [];
    }

    gavtaylor_image_uploader_respond( [ 'name' => $name, 'html' => gavtaylor_image_uploader_card( $name, $links ) ] );
}

/** Makes a short link for an image. Returns an error message, or '' if it worked. */
function gavtaylor_image_uploader_create_link( $name ) {
    // Always give a title: without one YOURLS fetches the address to look for it.
    $result = yourls_add_new_link( gavtaylor_image_uploader_url( $name ), '', gavtaylor_image_uploader_title( $name ) );

    return ( $result['status'] ?? '' ) === 'success' ? '' : yourls__( 'The short link could not be created.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN );
}

/** The image named in the request, which must be one the page lists. */
function gavtaylor_image_uploader_posted_image() {
    $name = gavtaylor_image_uploader_post( 'name' );
    if ( !gavtaylor_image_uploader_is_image( $name ) ) {
        gavtaylor_image_uploader_fail( 404, yourls__( 'That image no longer exists.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ) );
    }

    return $name;
}

function gavtaylor_image_uploader_post( $field ) {
    $value = $_POST[ $field ] ?? '';

    return is_string( $value ) ? $value : '';
}

function gavtaylor_image_uploader_check_nonce( $action ) {
    // With a message, yourls_verify_nonce() prints it and stops, under the status set here.
    gavtaylor_image_uploader_json_headers( 403 );
    yourls_verify_nonce(
        'gavtaylor_image_uploader_' . $action,
        gavtaylor_image_uploader_post( 'nonce' ),
        false,
        json_encode( [ 'error' => yourls__( 'This page has been open too long. Reload it and try again.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ) ] )
    );
    http_response_code( 200 );
}

function gavtaylor_image_uploader_json_headers( $status ) {
    http_response_code( $status );
    yourls_content_type_header( 'application/json' );
    yourls_no_cache_headers();
    header( 'X-Content-Type-Options: nosniff' );
}

function gavtaylor_image_uploader_respond( $data, $status = 200 ) {
    gavtaylor_image_uploader_json_headers( $status );
    echo json_encode( $data );
    exit;
}

function gavtaylor_image_uploader_fail( $status, $message ) {
    gavtaylor_image_uploader_respond( [ 'error' => $message ], $status );
}

// ---------------------------------------------------------------------------
// Images and their links
// ---------------------------------------------------------------------------

/** True for the plain name of an image in the folder: no paths, no symlinks. */
function gavtaylor_image_uploader_is_image( $name ) {
    $path = GAVTAYLOR_IMAGE_UPLOADER_DIR . '/' . $name;

    return preg_match( '/^[A-Za-z0-9_-]+\.(png|jpe?g|gif)$/D', $name ) && is_file( $path ) && !is_link( $path );
}

/** Image names, newest first. */
function gavtaylor_image_uploader_images() {
    $times = [];
    foreach ( @scandir( GAVTAYLOR_IMAGE_UPLOADER_DIR ) ?: [] as $name ) {
        if ( gavtaylor_image_uploader_is_image( $name ) ) {
            $times[ $name ] = filemtime( GAVTAYLOR_IMAGE_UPLOADER_DIR . '/' . $name );
        }
    }
    arsort( $times );

    return array_map( 'strval', array_keys( $times ) );
}

function gavtaylor_image_uploader_url( $name ) {
    return rtrim( GAVTAYLOR_IMAGE_UPLOADER_URL, '/' ) . '/' . $name;
}

function gavtaylor_image_uploader_date( $name ) {
    return yourls_date_i18n( 'j M Y, H:i', yourls_get_timestamp( filemtime( GAVTAYLOR_IMAGE_UPLOADER_DIR . '/' . $name ) ) );
}

/** What an image is called in link titles and to screen readers. */
function gavtaylor_image_uploader_title( $name ) {
    return yourls_s( 'Image uploaded %s', gavtaylor_image_uploader_date( $name ), GAVTAYLOR_IMAGE_UPLOADER_DOMAIN );
}

function gavtaylor_image_uploader_random_name() {
    $data    = random_bytes( 16 );
    $data[6] = chr( ord( $data[6] ) & 0x0f | 0x40 );
    $data[8] = chr( ord( $data[8] ) & 0x3f | 0x80 );

    return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $data ), 4 ) );
}

/**
 * Short links to images, as [ image name => [ link, ... ] ].
 *
 * Read from YOURLS's own table, so links made anywhere else in YOURLS are found too. An
 * image can have two addresses: GAVTAYLOR_IMAGE_UPLOADER_URL, and the folder's own if it is inside
 * the site.
 */
function gavtaylor_image_uploader_links() {
    $bases = [ gavtaylor_image_uploader_url( '' ) ];
    if ( str_starts_with( GAVTAYLOR_IMAGE_UPLOADER_DIR, YOURLS_ABSPATH . '/' ) ) {
        $bases[] = yourls_get_yourls_site() . substr( GAVTAYLOR_IMAGE_UPLOADER_DIR, strlen( YOURLS_ABSPATH ) ) . '/';
    }

    $links = [];
    foreach ( array_unique( $bases ) as $base ) {
        // Either scheme, as an old link may be http.
        $base = preg_replace( '#^https?:#i', '', $base );
        $rows = yourls_get_db( 'read-gavtaylor_image_uploader_links' )->fetchObjects(
            'SELECT `keyword`, `url`, `clicks` FROM `' . YOURLS_DB_TABLE_URL . '` WHERE `url` LIKE :url ORDER BY `timestamp`',
            [ 'url' => 'http%' . addcslashes( $base, '\\%_' ) . '%' ]
        );
        foreach ( $rows as $row ) {
            if ( preg_match( '#^https?:' . preg_quote( $base, '#' ) . '([^/?\#]+)$#iD', $row->url, $match ) ) {
                $links[ $match[1] ][ $row->keyword ] = $row;
            }
        }
    }

    return $links;
}

// ---------------------------------------------------------------------------
// Size limit
// ---------------------------------------------------------------------------

/** The plugin's limit, or PHP's own where that is lower. */
function gavtaylor_image_uploader_max_bytes() {
    $limits = [ (int) ( GAVTAYLOR_IMAGE_UPLOADER_MAX_MB * 1024 * 1024 ) ];
    foreach ( [ 'upload_max_filesize', 'post_max_size' ] as $setting ) {
        $bytes = ini_parse_quantity( ini_get( $setting ) );
        if ( $bytes > 0 ) { // 0 means no limit
            $limits[] = $bytes;
        }
    }

    return min( $limits );
}

function gavtaylor_image_uploader_size( $bytes ) {
    return $bytes >= 1024 * 1024
        ? yourls_s( '%s MB', round( $bytes / 1024 / 1024, 1 ), GAVTAYLOR_IMAGE_UPLOADER_DOMAIN )
        : yourls_s( '%s KB', max( 1, round( $bytes / 1024 ) ), GAVTAYLOR_IMAGE_UPLOADER_DOMAIN );
}

function gavtaylor_image_uploader_too_big_message() {
    return yourls_s(
        'That image is too big. The limit is %s.',
        gavtaylor_image_uploader_size( gavtaylor_image_uploader_max_bytes() ),
        GAVTAYLOR_IMAGE_UPLOADER_DOMAIN
    );
}

// ---------------------------------------------------------------------------
// The page
// ---------------------------------------------------------------------------

function gavtaylor_image_uploader_is_current_page( $args ) {
    return $args[0] === 'plugin_page_' . GAVTAYLOR_IMAGE_UPLOADER_PAGE;
}

/** YOURLS sets no viewport, so without this a phone shows the page zoomed out. */
function gavtaylor_image_uploader_head_meta( $args ) {
    if ( gavtaylor_image_uploader_is_current_page( $args ) ) {
        echo '<meta name="viewport" content="width=device-width, initial-scale=1" />' . "\n";
    }
}

function gavtaylor_image_uploader_head( $args ) {
    if ( gavtaylor_image_uploader_is_current_page( $args ) ) {
        $assets = yourls_plugin_url( __DIR__ ) . '/assets';
        printf( '<link rel="stylesheet" href="%s/images.css?v=%s" />' . "\n", yourls_esc_attr( $assets ), GAVTAYLOR_IMAGE_UPLOADER_VERSION );
        printf( '<script src="%s/images.js?v=%s" defer></script>' . "\n", yourls_esc_attr( $assets ), GAVTAYLOR_IMAGE_UPLOADER_VERSION );
    }
}

/** The words the script shows. */
function gavtaylor_image_uploader_script_text() {
    return [
        'waiting'      => yourls__( 'waiting…', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
        'uploading'    => yourls__( 'uploading…', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
        'uploaded'     => yourls__( 'uploaded.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
        'image'        => yourls__( 'Image', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
        'too_big'      => gavtaylor_image_uploader_too_big_message(),
        'offline'      => yourls__( 'The server could not be reached. Check your connection and try again.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
        'logged_out'   => yourls__( 'You have been logged out. Reload the page to log in again.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
        'failed'       => yourls__( 'Something went wrong on the server. Try again.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
        'empty_paste'  => yourls__( 'There is no image on the clipboard.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
        'empty_drop'   => yourls__( 'That was not an image file. Save the image first, or copy and paste it.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
        'copy_failed'  => yourls__( 'Could not copy. The address is selected, so you can copy it yourself.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
        'link_created' => yourls__( 'Short link created.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
        'delete_text'  => yourls__( 'Links to it will stop working, and it can\'t be undone.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
        'delete_links' => yourls__( 'This also deletes:', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
        'deleted'      => yourls__( 'Image deleted.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ),
    ];
}

function gavtaylor_image_uploader_page() {
    $images = gavtaylor_image_uploader_images();
    $links  = gavtaylor_image_uploader_links();
    $pages  = max( 1, (int) ceil( count( $images ) / GAVTAYLOR_IMAGE_UPLOADER_PER_PAGE ) );
    $number = min( $pages, max( 1, (int) ( is_string( $_GET['p'] ?? '' ) ? ( $_GET['p'] ?? 1 ) : 1 ) ) );
    $shown  = array_slice( $images, ( $number - 1 ) * GAVTAYLOR_IMAGE_UPLOADER_PER_PAGE, GAVTAYLOR_IMAGE_UPLOADER_PER_PAGE );
    $max    = gavtaylor_image_uploader_max_bytes();
    ?>
    <main role="main" id="gavtaylor-iu"
        data-max-bytes="<?php echo $max; ?>"
        data-url="<?php echo yourls_esc_attr( gavtaylor_image_uploader_page_url() ); ?>"
        data-text="<?php echo yourls_esc_attr( json_encode( gavtaylor_image_uploader_script_text() ) ); ?>"
        data-nonce-upload="<?php echo yourls_create_nonce( 'gavtaylor_image_uploader_upload' ); ?>"
        data-nonce-delete="<?php echo yourls_create_nonce( 'gavtaylor_image_uploader_delete' ); ?>"
        data-nonce-link="<?php echo yourls_create_nonce( 'gavtaylor_image_uploader_link' ); ?>">
        <h2><?php yourls_e( 'Images', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ); ?></h2>

        <?php if ( !is_dir( GAVTAYLOR_IMAGE_UPLOADER_DIR ) || !is_writable( GAVTAYLOR_IMAGE_UPLOADER_DIR ) ) { ?>
            <p class="gavtaylor-iu-message gavtaylor-iu-error"><?php yourls_e( 'Images can\'t be saved: the image folder is missing, or PHP can\'t write to it.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ); ?></p>
        <?php } ?>

        <div class="gavtaylor-iu-drop" id="gavtaylor-iu-drop">
            <p class="gavtaylor-iu-drop-title"><?php yourls_e( 'Paste or drop an image here', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ); ?></p>
            <p>
                <input type="file" id="gavtaylor-iu-file" class="gavtaylor-iu-file" accept="image/png,image/jpeg,image/gif" multiple>
                <label for="gavtaylor-iu-file" class="gavtaylor-iu-button gavtaylor-iu-primary"><?php yourls_e( 'Choose images', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ); ?></label>
            </p>
            <p class="gavtaylor-iu-hint"><?php yourls_se( 'PNG, JPEG or GIF, up to %s', gavtaylor_image_uploader_size( $max ), GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ); ?></p>
            <p><label class="gavtaylor-iu-check"><input type="checkbox" id="gavtaylor-iu-shorten"> <?php yourls_e( 'Create a short link', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ); ?></label></p>
        </div>
        <noscript><p class="gavtaylor-iu-message gavtaylor-iu-error"><?php yourls_e( 'This page needs JavaScript.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ); ?></p></noscript>

        <div id="gavtaylor-iu-messages" role="status"></div>

        <h3 id="gavtaylor-iu-heading" tabindex="-1"><?php yourls_e( 'Uploaded images', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ); ?> (<span id="gavtaylor-iu-count"><?php echo count( $images ); ?></span>)</h3>
        <p id="gavtaylor-iu-empty"<?php echo $images ? ' hidden' : ''; ?>><?php yourls_e( 'No images yet.', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ); ?></p>
        <ul id="gavtaylor-iu-list" class="gavtaylor-iu-list">
            <?php foreach ( $shown as $name ) {
                echo gavtaylor_image_uploader_card( $name, $links[ $name ] ?? [] );
            } ?>
        </ul>

        <?php gavtaylor_image_uploader_page_links( $number, $pages ); ?>

        <dialog id="gavtaylor-iu-dialog" class="gavtaylor-iu-dialog" aria-labelledby="gavtaylor-iu-dialog-title" aria-describedby="gavtaylor-iu-dialog-text">
            <h3 id="gavtaylor-iu-dialog-title"><?php yourls_e( 'Delete this image?', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ); ?></h3>
            <img id="gavtaylor-iu-dialog-image" src="" alt="">
            <p id="gavtaylor-iu-dialog-text"></p>
            <div class="gavtaylor-iu-actions">
                <button type="button" class="gavtaylor-iu-button" id="gavtaylor-iu-dialog-cancel" autofocus><?php yourls_e( 'Cancel', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ); ?></button>
                <button type="button" class="gavtaylor-iu-button gavtaylor-iu-danger" id="gavtaylor-iu-dialog-delete"><?php yourls_e( 'Delete', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ); ?></button>
            </div>
        </dialog>
    </main>
    <?php
}

function gavtaylor_image_uploader_page_url() {
    return yourls_admin_url( 'plugins.php?page=' . GAVTAYLOR_IMAGE_UPLOADER_PAGE );
}

/** Page numbers, with the same choice of pages as YOURLS's own list of links. */
function gavtaylor_image_uploader_page_links( $number, $pages ) {
    if ( $pages < 2 ) {
        return;
    }
    $start = max( min( $pages - 4, $number - 2 ), 1 );
    $end   = min( max( 5, $number + 2 ), $pages );

    printf( '<nav class="gavtaylor-iu-pages" aria-label="%s">', yourls_esc_attr__( 'Pages of images', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ) );
    echo '<p>' . sprintf( yourls_n( '%s page', '%s pages', $pages, GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ), $pages ) . '</p><ul>';
    if ( $start > 1 ) {
        gavtaylor_image_uploader_page_link( 1, yourls__( '&laquo; First', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ) );
    }
    for ( $i = $start; $i <= $end; $i++ ) {
        gavtaylor_image_uploader_page_link( $i, $i, $i === $number );
    }
    if ( $end < $pages ) {
        gavtaylor_image_uploader_page_link( $pages, yourls__( 'Last &raquo;', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ) );
    }
    echo '</ul></nav>';
}

function gavtaylor_image_uploader_page_link( $number, $label, $current = false ) {
    $about = is_int( $label ) ? yourls_s( 'Page %s', $label, GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ) : '';
    printf(
        '<li><a class="gavtaylor-iu-button" href="%s"%s%s>%s</a></li>',
        yourls_esc_attr( gavtaylor_image_uploader_page_url() . '&p=' . $number ),
        $about ? ' aria-label="' . yourls_esc_attr( $about ) . '"' : '',
        $current ? ' aria-current="page"' : '',
        $label
    );
}

/** One image in the list. Also sent back after an upload, for the page to insert. */
function gavtaylor_image_uploader_card( $name, $links ) {
    $address = gavtaylor_image_uploader_url( $name );
    $url     = yourls_esc_attr( $address );
    $title   = gavtaylor_image_uploader_title( $name );
    $alt     = yourls_esc_attr( $title );
    $meta    = yourls_esc_html(
        gavtaylor_image_uploader_date( $name ) . ', ' .
        gavtaylor_image_uploader_size( filesize( GAVTAYLOR_IMAGE_UPLOADER_DIR . '/' . $name ) )
    );
    $html    = <<<HTML
        <li class="gavtaylor-iu-card" data-name="$name" data-url="$url">
            <a class="gavtaylor-iu-thumb" href="$url" target="_blank" rel="noopener"><img src="$url" alt="$alt" loading="lazy"></a>
            <p class="gavtaylor-iu-meta">$meta</p>
        HTML;

    $label   = yourls__( 'Image address', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN );
    $html   .= gavtaylor_image_uploader_address( $label, $address, $title );
    $buttons = gavtaylor_image_uploader_button( 'copy', yourls__( 'Copy', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ), $label . ', ' . $title, '', $address );
    foreach ( $links as $link ) {
        $clicks   = (int) $link->clicks;
        $short    = yourls_link( $link->keyword );
        // With several links, each button says which one it copies.
        $copy     = count( $links ) > 1
            ? yourls_s( 'Copy %s', $link->keyword, GAVTAYLOR_IMAGE_UPLOADER_DOMAIN )
            : yourls__( 'Copy link', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN );
        $buttons .= gavtaylor_image_uploader_button( 'copy', $copy, $title, '', $short );
        $html    .= gavtaylor_image_uploader_address( yourls__( 'Short link', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ), $short, $title, 'data-short' );
        $html    .= sprintf(
            '<p class="gavtaylor-iu-meta"><a class="gavtaylor-iu-stats" href="%s">%s<span class="gavtaylor-iu-hidden">, %s</span></a></p>',
            yourls_esc_attr( yourls_statlink( $link->keyword ) ),
            sprintf( yourls_n( '%s click', '%s clicks', $clicks, GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ), $clicks ),
            yourls_esc_html( yourls_s( 'statistics for %s', $link->keyword, GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ) )
        );
    }

    if ( !$links ) {
        $buttons .= gavtaylor_image_uploader_button( 'link', yourls__( 'Create link', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ), $title );
    }
    $buttons .= gavtaylor_image_uploader_button( 'delete', yourls__( 'Delete', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ), $title, 'gavtaylor-iu-danger' );

    return $html . '<div class="gavtaylor-iu-actions">' . $buttons . '</div></li>';
}

function gavtaylor_image_uploader_address( $label, $url, $title, $attribute = '' ) {
    return sprintf(
        '<input type="text" class="gavtaylor-iu-address" readonly value="%s" aria-label="%s" %s>',
        yourls_esc_attr( $url ),
        yourls_esc_attr( $label . ', ' . $title ),
        $attribute
    );
}

/** A button, with what it acts on added for screen readers: the page has many alike. */
function gavtaylor_image_uploader_button( $do, $label, $about, $class = '', $value = '' ) {
    // A copy button's two labels. The stylesheet keeps room for the longer one.
    $labels = $do === 'copy'
        ? sprintf( 'data-label="%s" data-copied="%s"', yourls_esc_attr( $label ), yourls_esc_attr__( 'Copied', GAVTAYLOR_IMAGE_UPLOADER_DOMAIN ) )
        : '';

    return sprintf(
        '<button type="button" class="gavtaylor-iu-button %s" data-do="%s" value="%s" %s>%s<span class="gavtaylor-iu-hidden">, %s</span></button>',
        $class,
        $do,
        yourls_esc_attr( $value ),
        $labels,
        yourls_esc_html( $label ),
        yourls_esc_html( $about )
    );
}

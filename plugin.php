<?php
/*
Plugin Name: Image Uploader
Plugin URI: https://github.com/gavtaylor/yourls-image-uploader
Description: Paste, drop or choose an image on an admin page, and share its address or a short link to it.
Version: 1.0.0
Author: Gavin Taylor
Author URI: https://gavtaylor.uk
*/

if ( !defined( 'YOURLS_ABSPATH' ) ) die();

const IMAGE_UPLOADER_VERSION  = '1.0.0';
const IMAGE_UPLOADER_PAGE     = 'images';
const IMAGE_UPLOADER_PER_PAGE = 24;
const IMAGE_UPLOADER_TYPES    = [ 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif' ];

yourls_add_action( 'plugins_loaded', 'image_uploader_init' );
yourls_add_action( 'load-' . IMAGE_UPLOADER_PAGE, 'image_uploader_handle_request' );
yourls_add_action( 'html_head_meta', 'image_uploader_head_meta' );
yourls_add_action( 'html_head', 'image_uploader_head' );

/** Settings, each of which can be defined in user/config.php. */
function image_uploader_init() {
    if ( !defined( 'IMAGE_UPLOADER_DIR' ) ) {
        define( 'IMAGE_UPLOADER_DIR', YOURLS_ABSPATH . '/uploads' );
    }
    if ( !defined( 'IMAGE_UPLOADER_URL' ) ) {
        define( 'IMAGE_UPLOADER_URL', yourls_get_yourls_site() . '/uploads' );
    }
    if ( !defined( 'IMAGE_UPLOADER_MAX_MB' ) ) {
        define( 'IMAGE_UPLOADER_MAX_MB', 10 );
    }

    yourls_register_plugin_page( IMAGE_UPLOADER_PAGE, 'Images', 'image_uploader_page' );
}

// ---------------------------------------------------------------------------
// Requests
// ---------------------------------------------------------------------------

/** Runs before YOURLS prints anything, so a POST can be answered with JSON. */
function image_uploader_handle_request() {
    // YOURLS leaves its admin pages open to everyone when YOURLS_PRIVATE is off.
    if ( !defined( 'YOURLS_USER' ) ) {
        yourls_die( 'You need to be logged in to use this page.', 'Not allowed', 403 );
    }

    if ( $_SERVER['REQUEST_METHOD'] !== 'POST' ) {
        return;
    }

    // PHP throws away the whole form, nonce included, when it is over post_max_size.
    if ( !$_POST && (int) ( $_SERVER['CONTENT_LENGTH'] ?? 0 ) > 0 ) {
        image_uploader_fail( 413, image_uploader_too_big_message() );
    }

    switch ( image_uploader_post( 'do' ) ) {
        case 'upload':
            image_uploader_check_nonce( 'upload' );
            image_uploader_upload();
            break;
        case 'delete':
            image_uploader_check_nonce( 'delete' );
            image_uploader_delete();
            break;
        case 'link':
            image_uploader_check_nonce( 'link' );
            image_uploader_link();
            break;
        default:
            image_uploader_fail( 400, 'Unknown request.' );
    }
}

function image_uploader_upload() {
    $file  = $_FILES['image'] ?? [];
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;

    if ( $error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE ) {
        image_uploader_fail( 413, image_uploader_too_big_message() );
    }
    if ( $error !== UPLOAD_ERR_OK || !is_uploaded_file( $file['tmp_name'] ) ) {
        image_uploader_fail( 422, 'No image was received. Try again.' );
    }
    if ( filesize( $file['tmp_name'] ) > image_uploader_max_bytes() ) {
        image_uploader_fail( 413, image_uploader_too_big_message() );
    }

    // The type comes from the content. The name and type the browser sent are never used.
    $size      = @getimagesize( $file['tmp_name'] );
    $extension = IMAGE_UPLOADER_TYPES[ $size['mime'] ?? '' ] ?? null;
    if ( !$extension ) {
        image_uploader_fail( 422, 'Only PNG, JPEG and GIF images can be uploaded.' );
    }

    $name = image_uploader_random_name() . '.' . $extension;
    $path = IMAGE_UPLOADER_DIR . '/' . $name;
    // copy(), not move_uploaded_file(): a moved file keeps the temporary folder's
    // permissions, where a new one takes the image folder's (default ACLs included).
    if ( !@copy( $file['tmp_name'], $path ) ) {
        if ( is_file( $path ) ) {
            @unlink( $path );
        }
        image_uploader_fail( 500, 'The image could not be saved.' );
    }

    $warning = '';
    if ( image_uploader_post( 'shorten' ) === '1' ) {
        $warning = image_uploader_create_link( $name );
    }

    image_uploader_respond( [
        'name'    => $name,
        'warning' => $warning,
        'html'    => image_uploader_card( $name, image_uploader_links()[ $name ] ?? [] ),
    ] );
}

function image_uploader_delete() {
    $name  = image_uploader_posted_image();
    $links = image_uploader_links()[ $name ] ?? [];

    if ( !@unlink( IMAGE_UPLOADER_DIR . '/' . $name ) ) {
        image_uploader_fail( 500, 'The image could not be deleted.' );
    }
    foreach ( $links as $link ) {
        yourls_delete_link_by_keyword( $link->keyword );
    }

    image_uploader_respond( [ 'name' => $name ] );
}

function image_uploader_link() {
    $name  = image_uploader_posted_image();
    $links = image_uploader_links()[ $name ] ?? [];

    if ( !$links ) {
        $error = image_uploader_create_link( $name );
        if ( $error ) {
            image_uploader_fail( 500, $error );
        }
        $links = image_uploader_links()[ $name ] ?? [];
    }

    image_uploader_respond( [ 'name' => $name, 'html' => image_uploader_card( $name, $links ) ] );
}

/** Makes a short link for an image. Returns an error message, or '' if it worked. */
function image_uploader_create_link( $name ) {
    // Always give a title: without one YOURLS fetches the address to look for it.
    $result = yourls_add_new_link( image_uploader_url( $name ), '', 'Image uploaded ' . image_uploader_date( $name ) );

    return ( $result['status'] ?? '' ) === 'success' ? '' : 'The short link could not be created.';
}

/** The image named in the request, which must be one the page lists. */
function image_uploader_posted_image() {
    $name = image_uploader_post( 'name' );
    if ( !image_uploader_is_image( $name ) ) {
        image_uploader_fail( 404, 'That image no longer exists.' );
    }

    return $name;
}

function image_uploader_post( $field ) {
    $value = $_POST[ $field ] ?? '';

    return is_string( $value ) ? $value : '';
}

function image_uploader_check_nonce( $action ) {
    // With a message, yourls_verify_nonce() prints it and stops, under the status set here.
    image_uploader_json_headers( 403 );
    yourls_verify_nonce(
        'image_uploader_' . $action,
        image_uploader_post( 'nonce' ),
        false,
        json_encode( [ 'error' => 'This page has been open too long. Reload it and try again.' ] )
    );
    http_response_code( 200 );
}

function image_uploader_json_headers( $status ) {
    http_response_code( $status );
    yourls_content_type_header( 'application/json' );
    yourls_no_cache_headers();
    header( 'X-Content-Type-Options: nosniff' );
}

function image_uploader_respond( $data, $status = 200 ) {
    image_uploader_json_headers( $status );
    echo json_encode( $data );
    exit;
}

function image_uploader_fail( $status, $message ) {
    image_uploader_respond( [ 'error' => $message ], $status );
}

// ---------------------------------------------------------------------------
// Images and their links
// ---------------------------------------------------------------------------

/** True for the plain name of an image in the folder: no paths, no symlinks. */
function image_uploader_is_image( $name ) {
    $path = IMAGE_UPLOADER_DIR . '/' . $name;

    return preg_match( '/^[A-Za-z0-9_-]+\.(png|jpe?g|gif)$/D', $name ) && is_file( $path ) && !is_link( $path );
}

/** Image names, newest first. */
function image_uploader_images() {
    $times = [];
    foreach ( @scandir( IMAGE_UPLOADER_DIR ) ?: [] as $name ) {
        if ( image_uploader_is_image( $name ) ) {
            $times[ $name ] = filemtime( IMAGE_UPLOADER_DIR . '/' . $name );
        }
    }
    arsort( $times );

    return array_map( 'strval', array_keys( $times ) );
}

function image_uploader_url( $name ) {
    return rtrim( IMAGE_UPLOADER_URL, '/' ) . '/' . $name;
}

function image_uploader_date( $name ) {
    return yourls_date_i18n( 'j M Y, H:i', yourls_get_timestamp( filemtime( IMAGE_UPLOADER_DIR . '/' . $name ) ) );
}

function image_uploader_random_name() {
    $data    = random_bytes( 16 );
    $data[6] = chr( ord( $data[6] ) & 0x0f | 0x40 );
    $data[8] = chr( ord( $data[8] ) & 0x3f | 0x80 );

    return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $data ), 4 ) );
}

/**
 * Short links to images, as [ image name => [ link, ... ] ].
 *
 * Read from YOURLS's own table, so links made anywhere else in YOURLS are found too. An
 * image can have two addresses: IMAGE_UPLOADER_URL, and the folder's own if it is inside
 * the site.
 */
function image_uploader_links() {
    $bases = [ image_uploader_url( '' ) ];
    if ( str_starts_with( IMAGE_UPLOADER_DIR, YOURLS_ABSPATH . '/' ) ) {
        $bases[] = yourls_get_yourls_site() . substr( IMAGE_UPLOADER_DIR, strlen( YOURLS_ABSPATH ) ) . '/';
    }

    $links = [];
    foreach ( array_unique( $bases ) as $base ) {
        // Either scheme, as an old link may be http.
        $base = preg_replace( '#^https?:#i', '', $base );
        $rows = yourls_get_db( 'read-image_uploader_links' )->fetchObjects(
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
function image_uploader_max_bytes() {
    $limits = [ (int) ( IMAGE_UPLOADER_MAX_MB * 1024 * 1024 ) ];
    foreach ( [ 'upload_max_filesize', 'post_max_size' ] as $setting ) {
        $bytes = ini_parse_quantity( ini_get( $setting ) );
        if ( $bytes > 0 ) { // 0 means no limit
            $limits[] = $bytes;
        }
    }

    return min( $limits );
}

function image_uploader_size( $bytes ) {
    return $bytes >= 1024 * 1024
        ? round( $bytes / 1024 / 1024, 1 ) . ' MB'
        : max( 1, round( $bytes / 1024 ) ) . ' KB';
}

function image_uploader_too_big_message() {
    return 'That image is too big. The limit is ' . image_uploader_size( image_uploader_max_bytes() ) . '.';
}

// ---------------------------------------------------------------------------
// The page
// ---------------------------------------------------------------------------

function image_uploader_is_current_page( $args ) {
    return $args[0] === 'plugin_page_' . IMAGE_UPLOADER_PAGE;
}

/** YOURLS sets no viewport, so without this a phone shows the page zoomed out. */
function image_uploader_head_meta( $args ) {
    if ( image_uploader_is_current_page( $args ) ) {
        echo '<meta name="viewport" content="width=device-width, initial-scale=1" />' . "\n";
    }
}

function image_uploader_head( $args ) {
    if ( image_uploader_is_current_page( $args ) ) {
        $assets = yourls_plugin_url( __DIR__ ) . '/assets';
        printf( '<link rel="stylesheet" href="%s/images.css?v=%s" />' . "\n", yourls_esc_attr( $assets ), IMAGE_UPLOADER_VERSION );
        printf( '<script src="%s/images.js?v=%s" defer></script>' . "\n", yourls_esc_attr( $assets ), IMAGE_UPLOADER_VERSION );
    }
}

function image_uploader_page() {
    $images = image_uploader_images();
    $links  = image_uploader_links();
    $pages  = max( 1, (int) ceil( count( $images ) / IMAGE_UPLOADER_PER_PAGE ) );
    $number = min( $pages, max( 1, (int) ( is_string( $_GET['p'] ?? '' ) ? ( $_GET['p'] ?? 1 ) : 1 ) ) );
    $shown  = array_slice( $images, ( $number - 1 ) * IMAGE_UPLOADER_PER_PAGE, IMAGE_UPLOADER_PER_PAGE );
    $max    = image_uploader_max_bytes();
    ?>
    <main role="main" id="image-uploader"
        data-max-bytes="<?php echo $max; ?>"
        data-too-big="<?php echo yourls_esc_attr( image_uploader_too_big_message() ); ?>"
        data-nonce-upload="<?php echo yourls_create_nonce( 'image_uploader_upload' ); ?>"
        data-nonce-delete="<?php echo yourls_create_nonce( 'image_uploader_delete' ); ?>"
        data-nonce-link="<?php echo yourls_create_nonce( 'image_uploader_link' ); ?>">
        <h2>Images</h2>

        <?php if ( !is_dir( IMAGE_UPLOADER_DIR ) || !is_writable( IMAGE_UPLOADER_DIR ) ) { ?>
            <p class="iu-message iu-error">Images can't be saved: the image folder is missing, or PHP can't write to it.</p>
        <?php } ?>

        <div class="iu-drop" id="iu-drop">
            <p class="iu-drop-title">Paste or drop an image here</p>
            <p>
                <input type="file" id="iu-file" class="iu-file" accept="image/png,image/jpeg,image/gif" multiple>
                <label for="iu-file" class="iu-button iu-primary">Choose images</label>
            </p>
            <p class="iu-hint">PNG, JPEG or GIF, up to <?php echo image_uploader_size( $max ); ?></p>
            <p><label class="iu-check"><input type="checkbox" id="iu-shorten"> Create a short link</label></p>
        </div>
        <noscript><p class="iu-message iu-error">This page needs JavaScript.</p></noscript>

        <div id="iu-messages" role="status"></div>

        <h3 id="iu-heading" tabindex="-1">Uploaded images (<span id="iu-count"><?php echo count( $images ); ?></span>)</h3>
        <p id="iu-empty"<?php echo $images ? ' hidden' : ''; ?>>No images yet.</p>
        <ul id="iu-list" class="iu-list">
            <?php foreach ( $shown as $name ) {
                echo image_uploader_card( $name, $links[ $name ] ?? [] );
            } ?>
        </ul>

        <?php if ( $pages > 1 ) { ?>
            <nav class="iu-pages" aria-label="Pages of images">
                <?php
                image_uploader_page_link( $number - 1, $number > 1, 'Newer' );
                echo "<span>Page $number of $pages</span>";
                image_uploader_page_link( $number + 1, $number < $pages, 'Older' );
                ?>
            </nav>
        <?php } ?>

        <dialog id="iu-dialog" class="iu-dialog" aria-labelledby="iu-dialog-title" aria-describedby="iu-dialog-text">
            <h3 id="iu-dialog-title">Delete this image?</h3>
            <img id="iu-dialog-image" src="" alt="">
            <p id="iu-dialog-text"></p>
            <div class="iu-actions">
                <button type="button" class="iu-button" id="iu-dialog-cancel" autofocus>Cancel</button>
                <button type="button" class="iu-button iu-danger" id="iu-dialog-delete">Delete</button>
            </div>
        </dialog>
    </main>
    <?php
}

function image_uploader_page_link( $number, $enabled, $label ) {
    if ( $enabled ) {
        $url = yourls_admin_url( 'plugins.php?page=' . IMAGE_UPLOADER_PAGE . '&p=' . $number );
        printf( '<a class="iu-button" href="%s">%s</a>', yourls_esc_attr( $url ), $label );
    } else {
        echo '<span></span>';
    }
}

/** One image in the list. Also sent back after an upload, for the page to insert. */
function image_uploader_card( $name, $links ) {
    $url  = yourls_esc_attr( image_uploader_url( $name ) );
    $date = yourls_esc_attr( image_uploader_date( $name ) );
    $size = image_uploader_size( filesize( IMAGE_UPLOADER_DIR . '/' . $name ) );
    $html = <<<HTML
        <li class="iu-card" data-name="$name" data-url="$url">
            <a class="iu-thumb" href="$url" target="_blank" rel="noopener"><img src="$url" alt="Image uploaded $date" loading="lazy"></a>
            <p class="iu-meta">$date, $size</p>
        HTML;

    $html .= image_uploader_address( 'Image address', $url, $date );
    foreach ( $links as $link ) {
        $clicks = (int) $link->clicks;
        $html  .= image_uploader_address( 'Short link', yourls_esc_attr( yourls_link( $link->keyword ) ), $date, 'data-short' );
        $html  .= sprintf(
            '<p class="iu-meta"><a class="iu-stats" href="%s">%s %s<span class="iu-hidden">, statistics for %s</span></a></p>',
            yourls_esc_attr( yourls_statlink( $link->keyword ) ),
            $clicks,
            $clicks === 1 ? 'click' : 'clicks',
            yourls_esc_html( $link->keyword )
        );
    }

    $html .= '<div class="iu-actions">';
    if ( !$links ) {
        $html .= '<button type="button" class="iu-button" data-do="link">Create short link<span class="iu-hidden"> for image uploaded ' . $date . '</span></button>';
    }
    $html .= '<button type="button" class="iu-button iu-danger" data-do="delete">Delete<span class="iu-hidden"> image uploaded ' . $date . '</span></button>';

    return $html . '</div></li>';
}

function image_uploader_address( $label, $url, $date, $attribute = '' ) {
    return <<<HTML
        <div class="iu-address">
            <input type="text" readonly value="$url" aria-label="$label, image uploaded $date" $attribute>
            <button type="button" class="iu-button" data-do="copy">Copy<span class="iu-hidden"> $label, image uploaded $date</span></button>
        </div>
        HTML;
}

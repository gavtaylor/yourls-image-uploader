# Image Uploader

Adds an **Images** page to the YOURLS admin: paste, drop or choose an image, then share its
address or a short link to it.

Requires [YOURLS](https://yourls.org) `1.10` and above, and PHP `8.2` and above. Tested with
YOURLS 1.10.6 and 1.10.7-dev on PHP 8.5.

![The Images page: an area to paste or drop images, with the uploaded images below](screenshot.jpg)

## Usage

Open **Images** under Manage Plugins, then:

- **Paste** a screenshot anywhere on the page, **drop** image files on it, or press **Choose
  images**. Several at once is fine: each gets its own result.
- Tick **Create a short link** first to get a short link as well, with YOURLS's usual click
  stats. You can also add one to an image later.
- Every image is listed below, newest first, with buttons to copy its address or delete it.
  Deleting an image also deletes its short links.

It works on a phone and from the keyboard.

## Installation

1. In `/user/plugins`, create a new folder named `yourls-image-uploader`.
2. Drop these files in that directory.
3. Make a folder for the images that PHP can write to. By default that is `uploads` in the
   YOURLS folder. Stop anything in it from running (see below).
4. Go to the Plugins administration page (eg. `http://sho.rt/admin/plugins.php`) and activate
   the plugin.

### Settings

All optional, in `user/config.php`:

```php
define( 'GAVTAYLOR_IMAGE_UPLOADER_DIR', '/var/www/example/uploads' );      // no slash at the end
define( 'GAVTAYLOR_IMAGE_UPLOADER_URL', 'https://example.com/uploads' );   // the same folder on the web
define( 'GAVTAYLOR_IMAGE_UPLOADER_MAX_MB', 10 );
```

PHP has limits of its own, `upload_max_filesize` (2 MB unless changed) and `post_max_size`.
The page shows and uses whichever limit is lowest.

### Lock the image folder

The web server must never run a file from a folder PHP can write to. For Apache, in the
site's configuration:

```apache
<Directory /var/www/example/uploads>
    RewriteEngine Off
    AllowOverride None
    Options None
    Require all denied
    <FilesMatch "^[A-Za-z0-9_-]+\.(png|jpe?g|gif)$">
        Require all granted
    </FilesMatch>
    Header always set X-Content-Type-Options nosniff
</Directory>
```

## How it stays safe

- The page uses the YOURLS login, and every action needs a YOURLS nonce. It refuses to work
  if YOURLS is set up without a login (`YOURLS_PRIVATE` off).
- Only PNG, JPEG and GIF are accepted, judged by the file's content. Its name is ignored:
  each image gets a random one.
- It never fetches an image from an address or a path on the server.

Images are public: anyone with the address can see them without logging in. They are stored
exactly as uploaded, so a phone photo keeps its details, which can include where it was
taken.

## Translations

`languages/gavtaylor_image_uploader.pot` lists every piece of text. Save a translation beside
it as `gavtaylor_image_uploader-fr_FR.mo`, with your own locale.

## Development

```bash
docker compose up -d --build
```

YOURLS is then at <http://localhost:8150/admin/>, with the login `admin@example.com` /
`letmein123`. Run the checks against it with:

```bash
python3 tests/run.py
```

To try it on YOURLS's development version, start with an empty copy built from `master`:

```bash
docker compose down --volumes
YOURLS_REF=refs/heads/master docker compose up -d --build
```

## License

This package is licensed under the [MIT License](LICENSE).

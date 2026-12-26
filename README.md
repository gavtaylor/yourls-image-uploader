# YOURLS Image Uploader

A [YOURLS](https://yourls.org) plugin that adds an **Images** page to the admin. Paste, drop
or choose an image, then share its address or a short link to it.

- Several images at once, each with its own result.
- An optional short link for each image, with YOURLS's usual click stats.
- All your images on the same page, newest first, with copy and delete buttons.
- Works on a phone and from the keyboard.
- Plain PHP and JavaScript: no build step, no external scripts, no extra database table.

Needs YOURLS 1.10 or later and PHP 8.2 or later. Tested with YOURLS 1.10.6 on PHP 8.5.

## Install

1. Put this repository in `user/plugins/yourls-image-uploader`.
2. Make a folder for the images that PHP can write to. By default that is `uploads` in the
   YOURLS folder.
3. Stop anything in that folder from running (see below).
4. Turn on **Image Uploader** on the Manage Plugins page. The new page is listed under it.

### Settings

All optional, in `user/config.php`:

```php
define( 'IMAGE_UPLOADER_DIR', '/var/www/example/uploads' );      // no slash at the end
define( 'IMAGE_UPLOADER_URL', 'https://example.com/uploads' );   // the same folder on the web
define( 'IMAGE_UPLOADER_MAX_MB', 10 );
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

Deleting an image also deletes its short links.

## Development

```bash
docker compose up -d --build
```

YOURLS is then at <http://localhost:8150/admin/>, with the login `admin@example.com` /
`letmein123`. Run the checks against it with:

```bash
python3 tests/run.py
```

## Licence

[MIT](LICENSE)

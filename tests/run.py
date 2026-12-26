#!/usr/bin/env python3
"""Checks the plugin over HTTP against the local Docker copy (docker compose up -d)."""
import http.cookiejar, json, os, re, struct, subprocess, sys, urllib.error, urllib.parse, urllib.request, zlib

SITE = os.environ.get('SITE_URL', 'http://localhost:8150')
PAGE = SITE + '/admin/plugins.php?page=gavtaylor_image_uploader'
failures = 0


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


anonymous = urllib.request.build_opener(NoRedirect)
user = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def check(label, passed, detail=''):
    global failures
    failures += not passed
    print(('ok    ' if passed else 'FAIL  ') + label + ('' if passed else f'  -> {detail}'))


def request(opener, url, fields=None, image=None, filename='x.png'):
    """Returns (status, headers, body). Fields make it a multipart POST."""
    data, headers = None, {}
    if fields is not None:
        boundary, parts = 'test-boundary-7f3a', []
        for name, value in fields.items():
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode())
        if image is not None:
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="image"; filename="{filename}"\r\n'
                         f'Content-Type: image/png\r\n\r\n'.encode() + image + b'\r\n')
        data = b''.join(parts) + f'--{boundary}--\r\n'.encode()
        headers['Content-Type'] = 'multipart/form-data; boundary=' + boundary
    try:
        response = opener.open(urllib.request.Request(url, data, headers), timeout=30)
    except urllib.error.HTTPError as error:
        response = error
    return response.status, response.headers, response.read()


def post(action, fields, opener=user, nonce=None, **kwargs):
    fields = {'do': action, 'nonce': nonces[action] if nonce is None else nonce, **fields}
    status, headers, body = request(opener, PAGE, fields, **kwargs)
    try:
        return status, json.loads(body)
    except ValueError:
        return status, {'not_json': body[:300].decode(errors='replace')}


def container(*command, stdin=None):
    return subprocess.run(['docker', 'compose', 'exec', '-T', 'app', *command],
                          input=stdin, capture_output=True, text=True, check=False).stdout


def png(padding=0):
    def chunk(kind, data):
        return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data))
    return (b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', 40, 30, 8, 2, 0, 0, 0))
            + (chunk(b'teSt', b'\0' * padding) if padding else b'')
            + chunk(b'IDAT', zlib.compress((b'\0' + b'\x1f\x6a\x91' * 40) * 30)) + chunk(b'IEND', b''))


GIF = b'GIF89a\x01\x00\x01\x00\x80\x00\x00\xff\x00\x00\x00\x00\x00!\xf9\x04\x00\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;'
JPEG = (b'\xff\xd8\xff\xe0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00'
        b'\xff\xc0\x00\x0b\x08\x00\x01\x00\x01\x01\x01\x11\x00\xff\xd9')


def files():
    return sorted(container('ls', '/var/www/yourls/i/ul').split())


# Logged out
status, _, body = request(anonymous, PAGE)
check('logged out: page shows the login form', b'name="password"' in body and b'id="gavtaylor-iu"' not in body)
before = files()
status, _, body = request(anonymous, PAGE, {'do': 'upload', 'nonce': 'x'}, png())
check('logged out: upload refused', b'name="password"' in body and files() == before, body[:200])
status, headers, _ = request(anonymous, SITE + '/i/')
check('/i/ redirects to the page', status == 302 and headers['Location'] == PAGE, headers['Location'])

# Log in through the normal form
_, _, body = request(user, PAGE)
nonce = re.search(rb'name="nonce" value="(\w+)"', body)[1].decode()
login = urllib.parse.urlencode({'username': 'admin@example.com', 'password': 'letmein123', 'nonce': nonce}).encode()
body = user.open(PAGE, login).read().decode()
check('login returns to the page', 'id="gavtaylor-iu"' in body)
nonces = dict(re.findall(r'data-nonce-(\w+)="(\w+)"', body))
check('PHP limits raised for admin', 'up to 10 MB' in body)

# Uploads
names = {}
for kind, content in {'png': png(), 'gif': GIF, 'jpg': JPEG}.items():
    status, data = post('upload', {}, image=content, filename='../../evil.php')
    name = names[kind] = data.get('name', '')
    check(f'{kind}: uploaded under a random name', status == 200 and re.fullmatch(r'[0-9a-f-]{36}\.' + kind, name), data)
    for path in ('/i/', '/i/ul/'):
        status, headers, body = request(anonymous, SITE + path + name)
        check(f'{kind}: {path}<name> loads logged out', status == 200 and body == content, status)

for label, content, filename in [
    ('text', b'hello', 'x.png'), ('html', b'<html><script>alert(1)</script></html>', 'x.png'),
    ('svg', b'<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', 'x.svg'),
    ('php renamed to png', b'<?php echo 1;', 'x.png'), ('webp', b'RIFF\x1a\0\0\0WEBPVP8L\x0d\0\0\0\x2f\0\0\0\x10\x07\x10\x11\x11\x88\x88\xfe\x07\0', 'x.webp'),
    ('empty file', b'', 'x.png'),
]:
    before = files()
    status, data = post('upload', {}, image=content, filename=filename)
    check(f'refused: {label}', status == 422 and 'error' in data and files() == before, (status, data))

status, data = post('upload', {})
check('refused: no file sent', status == 422, (status, data))
status, data = post('upload', {'image': 'http://example.com/x.png'})
check('refused: an address instead of a file', status == 422, (status, data))
status, data = post('upload', {}, image=png(9 * 1024 * 1024))
check('9 MB accepted', status == 200, (status, data))
names['big'] = data.get('name', '')
for size in (11, 14):  # over upload_max_filesize, then over post_max_size
    before = files()
    status, data = post('upload', {}, image=png(size * 1024 * 1024))
    check(f'refused: {size} MB', status == 413 and 'too big' in data.get('error', '') and files() == before, (status, data))

# Nonces
for action in ('upload', 'delete', 'link'):
    before = files()
    for label, bad in (('missing', ''), ('wrong', '0123456789'), ("another action's", nonces['link' if action != 'link' else 'upload'])):
        status, data = post(action, {'name': names['png']}, nonce=bad, image=png())
        check(f'{action}: {label} nonce refused', status == 403 and 'error' in data and files() == before, (status, data))

# Short links
status, data = post('upload', {'shorten': '1'}, image=png())
name = names['linked'] = data.get('name', '')
short = re.search(r'value="([^"]+)"[^>]*data-short', data.get('html', ''))
check('upload with a short link', short and not data['warning'], data)
short = short[1]
status, headers, _ = request(anonymous, short)
check('short link leads to the image', status in (301, 302) and headers['Location'] == f'{SITE}/i/{name}', headers['Location'])
_, _, body = request(user, PAGE)
card = re.search(rf'data-name="{name}".*?</li>', body.decode(), re.S)[0]
check('its click is counted', '>1 click<' in card, card)
status, data = post('link', {'name': names['gif']})
check('short link for an existing image', status == 200 and 'data-short' in data.get('html', ''), data)
first = re.search(r'value="([^"]+)"[^>]*data-short', data['html'])[1]
status, data = post('link', {'name': names['gif']})
check('asking twice gives the same link', data.get('html', '').count('data-short') == 1 and first in data['html'], data)

# Delete
status, data = post('delete', {'name': name})
check('delete removes the image', status == 200 and name not in files(), data)
status, headers, _ = request(anonymous, short)
check('and its short link', headers['Location'] in (SITE, SITE + '/'), headers['Location'])
check('deleted image is a 404', request(anonymous, f'{SITE}/i/{name}')[0] == 404)
container('sh', '-c', 'cd /var/www/yourls/i/ul && echo secret > /tmp/secret.png && ln -sf /tmp/secret.png link.png'
                      ' && echo "<?php echo 6*7;" > run.php && cp run.php both.php.png && echo x > notes.txt')
for bad in ('../../index.php', '../../user/config.php', '/etc/passwd', 'notes.txt', 'run.php', 'link.png', 'a.png\n', '.', '', 'nope.png'):
    status, data = post('delete', {'name': bad})
    check(f'delete refused: {bad!r}', status == 404, (status, data))
listed = request(user, PAGE)[2].decode()
check('only real images are listed', 'link.png' not in listed and 'run.php' not in listed and 'notes.txt' not in listed)

# Page numbers. Enough old, empty images for ten pages or more
def pages(number):
    html = request(user, f'{PAGE}&p={number}')[2].decode()
    nav = html[html.index('class="gavtaylor-iu-pages"'):].split('</nav>')[0]
    current = re.findall(r'aria-current="page">(\d+)<', nav)
    return html, current, re.findall(r'<a [^>]*[?;&]p=(\d+)"[^>]*>([^<]+)</a>', nav)


container('sh', '-c', 'cd /var/www/yourls/i/ul && for i in $(seq 240); do touch -d 2001-01-01 page-test-$i.png; done')
last = -(-sum(name.endswith(('.png', '.jpg', '.jpeg', '.gif')) for name in files()) // 24)
html, current, shown = pages(1)
check('page 1 links to 1-5 and the last', [int(n) for n, _ in shown] == [1, 2, 3, 4, 5, last] and current == ['1'], shown)
html, current, shown = pages(6)
check('page 6 links to the first, 4-8 and the last', [int(n) for n, _ in shown] == [1, 4, 5, 6, 7, 8, last] and current == ['6'], shown)
html, current, shown = pages(last)
check('the last page links to the first and the last five', [int(n) for n, _ in shown] == [1, *range(last - 4, last + 1)] and current == [str(last)], shown)
check('the last page has images', 'class="gavtaylor-iu-card"' in html)
check('a page past the end shows the last one', pages(9999)[1] == [str(last)])
check('a page that is not a number shows the first', pages('x')[1] == ['1'])
if not os.environ.get('KEEP_PAGES'):
    container('sh', '-c', 'rm -f /var/www/yourls/i/ul/page-test-*.png')

# Nothing in the image folder runs, and PHP can't change the plugin
for path in ('run.php', 'notes.txt'):
    check(f'{path} in the image folder is refused', request(anonymous, f'{SITE}/i/ul/{path}')[0] == 403)
check('PHP code named .png is not run', b'42' not in request(anonymous, f'{SITE}/i/ul/both.php.png')[2])
writable = container('su', '-s', '/bin/sh', 'www-data', '-c',
                     'find /var/www/yourls -path /var/www/yourls/i/ul -prune -o -writable -print')
check('PHP can write only to the image folder', writable == '', writable)
container('sh', '-c', 'cd /var/www/yourls/i/ul && rm -f link.png run.php both.php.png notes.txt')

print(f'\n{failures} failed' if failures else '\nAll passed')
sys.exit(bool(failures))

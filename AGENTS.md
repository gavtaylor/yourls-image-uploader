# Agent notes for yourls-image-uploader

A YOURLS plugin, live on gav.link. [`README.md`](README.md) says what it does and how to set
it up. This repo is public: keep server details, addresses and anything private out of it.

gav.link itself is managed by the `yourls` role in the private repo `taylorNET`, whose
`AGENTS.md` points back here. That role installs a pinned version of this plugin and owns the
site's Apache rules, PHP limits, settings and the image folder's permissions. Changing those
is a change there, not here.

## Layout

- `plugin.php`: everything on the server side. `assets/`: the page's CSS and JavaScript.
- `languages/`: the translation template. Remake it when any text changes (command below).
- `dev/`: the local test copy. `dev/apache.conf` and `dev/user.ini` mirror the live site's
  rules, so keep them in step with the `yourls` role.
- `tests/run.py`: checks over HTTP against that copy (port 8150, from the `agent-toolkit`
  port registry). It takes a few seconds. Run it after every change, and check page changes
  in a browser as well, at phone width too.

## YOURLS's own rules

The plugin follows YOURLS's [plugin guide](https://yourls.org/docs/development/plugins),
[coding standards](https://yourls.org/docs/development/coding-standards) and
[sample plugin](https://github.com/YOURLS/plugin-sample). In particular:

- Prefix everything with `gavtaylor_image_uploader_`, constants and the page's address
  included, and `gavtaylor-iu-` in HTML and CSS. Never use `yourls_`.
- Never print text directly: use `yourls__()` and its relatives with this plugin's text
  domain. The script's words come from `gavtaylor_image_uploader_script_text()`. Then run:
  `xgettext -L PHP --from-code=UTF-8 -kyourls__ -kyourls_e -kyourls_s -kyourls_se -kyourls_esc_attr_e -kyourls_esc_attr__ -kyourls_n:1,2 --package-name="YOURLS Image Uploader" -o languages/gavtaylor_image_uploader.pot plugin.php`
- Don't hardcode an address or path. Snake case, four spaces, spaces inside brackets.
- Keep the README in the sample plugin's order.
- The test copy runs with `YOURLS_DEBUG` on, which prints a wide log under every page: ignore
  it when checking phone width. Before a release, run the checks on YOURLS's
  development version too (the README says how).

## Decisions to keep

- **PHP can write to the image folder and nowhere else**, never the plugin's own folder.
- **Uploads are judged by content**, limited to PNG, JPEG and GIF, and given random names.
  Never use the name or type the browser sent, and never fetch from an address or path.
- **Save with `copy()`, not `move_uploaded_file()`.** A moved file keeps the temporary
  folder's permissions. A new one takes the image folder's default ACLs.
- **Always give `yourls_add_new_link()` a title.** Without one YOURLS fetches the address to
  look for it.
- **Requests are answered on the `load-gavtaylor_image_uploader` action**, which YOURLS runs after its login
  check and before it prints any HTML.
- **No table of its own.** Short links are found in YOURLS's table by the image's address, so
  links made elsewhere in YOURLS show up too.
- **Never print anything when `plugin.php` loads.** It loads on every request, short links
  and YOURLS's own JSON answers included.
- No jQuery and no external scripts. YOURLS loads jQuery itself, but don't use it.

## Releasing

Change the version in both places at the top of `plugin.php` (the header and
`GAVTAYLOR_IMAGE_UPLOADER_VERSION`, which also refreshes browsers' copies of the assets), tag it
`vX.Y.Z`, then update the version and checksum in the `yourls` role.
Versions stay at `0.x` until Gavin says it is ready for `v1.0.0`.

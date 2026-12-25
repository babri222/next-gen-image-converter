# Next-Gen Image Converter

WordPress plugin that converts JPEG and PNG images to WebP, serves them to visitors, and compresses large uploads. Everything runs on your own server: no account, no API key.

Developed by [EaseCodifier](https://easecodifier.com).

## Features

- Converts new uploads automatically, including every thumbnail size
- Bulk converts the existing library in small batches, with pause and resume
- Serves WebP with `<picture>` tags (works with any server or CDN) or with server rewrite rules (Apache, LiteSpeed, Nginx snippet)
- Compresses large uploads (default limits: 2048px, 500 KB) and keeps a backup of each original
- Dry run, optimize and restore for existing images
- Lazy loading, `fetchpriority` and missing width/height

## Requirements

WordPress 5.8+, PHP 7.4+, and Imagick or GD with WebP support.

## Installation

1. Click **Code → Download ZIP** and unpack it.
2. Rename the folder to `next-gen-image-converter` and upload it to `wp-content/plugins/`.
3. Activate the plugin, then open **Settings → Next-Gen Images**.

See [readme.txt](readme.txt) for the FAQ and changelog.

## License

GPL-2.0-or-later

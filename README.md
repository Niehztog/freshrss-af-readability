# Article Full Text FreshRSS Extension - Graby branch

This FreshRSS extension uses the [Graby](https://github.com/j0k3r/graby) library for fetching full article contents, which is based on [full-text-rss by fivefilters](https://bitbucket.org/fivefilters/full-text-rss). This leads to a lot better results than using [Fivefilters Readability.php library](https://github.com/fivefilters/readability.php), as `full-text-rss` comes with a large collection of site-specific extraction rules and processes Open Graph HTML tags to extract article images.
It does **not** require any docker containers or external services to work.

## Adding site-specific configs

Graby uses [full-text-rss site patterns](https://help.fivefilters.org/full-text-rss/site-patterns.html) to extract content for specific sites. If a site is not supported or produces poor results, you can add a custom config file to `vendor/j0k3r/graby-site-config/` following the format described in the link above. To share your config with the community, submit a pull request to the [ftr-site-config repository](https://github.com/fivefilters/ftr-site-config).

## Features
- Extracts full article content using [Graby](https://github.com/j0k3r/graby)
- Works without any external services
- Preserves original formatting when possible
- Leaves out the headline of the web page if it repeats the article title, which FreshRSS already displays

## Requirements
- PHP 8.2+
- ext-tidy
- ext-dom
- ext-xml
- ext-curl
- ext-mbstring

(verify by `php -m` and `php -v` in the webserver's terminal or check the phpinfo output)

## Installation

The [releases](https://github.com/Niehztog/freshrss-af-readability/releases) contain the version that uses Readability.php. To install the one that uses Graby, clone this branch:

1. Go to the `extensions` directory of your FreshRSS:
   - Docker: `/var/www/FreshRSS/extensions/`
   - Manual install: `/path/to/FreshRSS/extensions/`
2. Run `git clone --single-branch --branch full-text-rss https://github.com/Niehztog/freshrss-af-readability.git xExtension-Af_Readability`
3. Make sure that the web server can read the files, e.g. with `chown -R www-data:www-data /path/to/FreshRSS/extensions/xExtension-Af_Readability`

Alternatively, download the [zip file of this branch](https://github.com/Niehztog/freshrss-af-readability/archive/refs/heads/full-text-rss.zip), extract it and rename the folder to `xExtension-Af_Readability`.

### Updating

The history of this branch changes whenever it is moved to a new version of the extension. Therefore, `git pull` does not work. Use these commands instead, which discard your changes to existing files, but keep the site configs you have added:

```sh
cd /path/to/FreshRSS/extensions/xExtension-Af_Readability
git fetch
git reset --hard origin/full-text-rss
```

FreshRSS keeps your settings.

This guide used to recommend the folder name `af_readability`. If you switch to `xExtension-Af_Readability`, **delete the old folder**. Otherwise, FreshRSS continues to use the version in there.

## Activation

Each user enables the extension for themselves. This does not require an administrator.

1. **Open** the menu in the upper right corner of FreshRSS and click "Extensions" in the "Configuration" section
2. **Find** "Af_Readability" in the list of user extensions
3. **Click** the toggle switch to enable the extension

## Configuration

### Enabling the plugin for a feed

1. Click the gear icon next to "Af_Readability" in the list of extensions
2. Activate the checkbox for the feeds or categories for which you want the plugin to fetch full article contents
3. Click "Submit" to apply your settings

### Removing unwanted elements

If the extracted articles of a feed contain elements you do not want, such as icons, teasers or a second headline, remove them with FreshRSS's own option:

1. Open the settings of the feed in FreshRSS
2. In the "Advanced" section, fill in "CSS selector of the elements to remove", e.g. `aside, .share-bar, img[src$=".svg"]`
3. Click "Submit" to apply your settings

The selector is applied to the original web page as well as to the extracted article, so you can use the class names shown by the developer tools of your browser. Like the plugin itself, it only affects articles fetched from then on.

### Articles on your local network

Graby does not contact internal addresses such as `127.0.0.1` or `192.168.1.10`, nor any ports other than 80, 443 and 8080. This way, a feed cannot use the extension to read pages from your network.

FreshRSS's internal host allowlist has no effect on Graby. If you follow a feed whose articles are on your own network, they keep the content provided by the feed.

## Usage Notes

- The extension processes **NEW** articles when they are first fetched
- Existing articles won't be automatically reprocessed

To reprocess existing articles:
  1. Go to "Manage" → "Archiving" → "Delete all articles" (consider this step carefully)
  2. Refresh your feeds to fetch articles again
- "Clear cache" won't reprocess existing articles

## Limitations
Some web servers temporarily block too many subsequent HTTP requests from the same IP address. In the case of af_readability, the plugin tries to fetch multiple URLs from all new feed items one after the other without delay. This is often the reason why some article contents are not displayed properly.

An article whose web page cannot be fetched keeps the content provided by the feed. The extension does not try again later.

## Troubleshooting

- If articles aren't showing full text:
  - Ensure the extension is properly activated
  - Try deleting and refetching articles as described above
  - Check FreshRSS protocol for error messages related to the plugin

## Development

The automated tests install the extension in an unused copy of FreshRSS and check the articles it stores. They need PHP with the extensions `curl`, `iconv`, `pdo_sqlite` and `tidy`:

```sh
git clone --depth 1 --branch latest https://github.com/FreshRSS/FreshRSS.git /tmp/freshrss
php tests/run.php /tmp/freshrss
```

Translations are in the folder `i18n`. To add a language, copy `i18n/en/ext.php` to a folder with the [language code of FreshRSS](https://github.com/FreshRSS/FreshRSS/tree/edge/app/i18n).

Versions are only released from the branch `master`, onto which this branch is rebased.

## Based on:
- [ttrss-af_readability](https://github.com/tt-rss/tt-rss-plugin-af-readability) for Tiny Tiny RSS by Andrew Dolgov
- [xExtension-Readable](https://github.com/printfuck/xExtension-Readable) for FreshRSS by printfuck

[Official FreshRSS documentation](https://freshrss.github.io/FreshRSS/en/developers/03_Backend/05_Extensions.html) on writing extensions.

## License

This extension is licensed under the [GNU AGPL 3.0](LICENSE), like FreshRSS and xExtension-Readable. The libraries in `vendor` have their own licenses (MIT License, Apache License 2.0, GNU LGPL 3.0 and CC0 1.0).

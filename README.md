# Article Full Text FreshRSS Extension

This FreshRSS extension uses the [Fivefilters Readability.php library](https://github.com/fivefilters/readability.php) to extract the full text of an article. Most importantly, it does **not** require any docker containers or external services to work.

## Features
- Extracts full article content using [Readability.php library by Fivefilters](https://github.com/fivefilters/readability.php)
- Works entirely client-side (no external services required)
- Preserves original formatting when possible
- Leaves out the headline of the web page if it repeats the article title, which FreshRSS already displays

## Requirements
- FreshRSS 1.29+ (for older versions, use [version 0.7](https://github.com/Niehztog/freshrss-af-readability/tree/246e652) of this extension)
- PHP 8.1+
- ext-dom
- ext-xml
- ext-curl
- ext-mbstring

(verify by `php -m` and `php -v` in the webserver's terminal or check the phpinfo output)

## Installation

### Step-by-Step Installation Guide

1. **Download the extension**:
   - Clone this repository or download the ZIP file and extract it
   - The extension folder should be named `af_readability`

2. **Copy to FreshRSS extensions folder**:
   - Place the `af_readability` folder in your FreshRSS `extensions` directory
   - Typical paths:
     - Docker: `/usr/share/freshrss/extensions/`
     - Manual install: `/path/to/FreshRSS/extensions/`

3. **Set proper permissions**:
   - Ensure the web server has read access to the extension files
   - Example: `chown -R www-data:www-data /path/to/extensions/af_readability`

## Activation

1. **Log in** to your FreshRSS instance as an administrator
2. **Navigate** to the "System configuration" section in the admin panel
3. **Click** on the "Extensions" tab
4. **Find** "Af_Readability" in the list of available extensions
5. **Click** the toggle switch to enable the extension
6. **Click** "Save" to apply changes

## Configuration

### Enabling the plugin for a feed

1. After activation, go back to the "Extensions" tab in System configuration
2. Find "Af_Readability" in the list of active extensions
3. Click the gear/settings icon next to the extension name
4. Activate the checkbox for the feeds for which you want the plugin to fetch full article contents
5. Click "Save" to apply your settings

### Removing unwanted elements

If the extracted articles of a feed contain elements you do not want, such as icons, teasers or a second headline, remove them with FreshRSS's own option:

1. Open the settings of the feed in FreshRSS
2. In the "Advanced" section, fill in "CSS selector of the elements to remove", e.g. `aside, .share-bar, img[src$=".svg"]`
3. Click "Submit" to apply your settings

The selector is applied to the original web page as well as to the extracted article, so you can use the class names shown by the developer tools of your browser. Like the plugin itself, it only affects articles fetched from then on.

### Articles on your local network

From version 1.30, FreshRSS refuses to contact internal addresses such as `127.0.0.1` or `192.168.1.10`. This also applies to the articles fetched by this extension, so that a feed cannot use it to read pages from your network.

If you follow a feed whose articles are on your own network, add their host and port (e.g. `192.168.1.10:8080`) to the internal host allowlist in FreshRSS under "Settings" → "System configuration", see the [FreshRSS documentation](https://freshrss.github.io/FreshRSS/en/admins/09_AccessControl.html). Older versions of FreshRSS do not have this protection.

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

If a web server answers one of your feeds with HTTP 429 (Too Many Requests) or 503, FreshRSS does not contact it again for a while. The extension cannot fetch articles from this server either during that time. The other way round, FreshRSS continues to refresh your feeds if only an article is answered this way.

## Troubleshooting

- If articles aren't showing full text:
  - Ensure the extension is properly activated
  - Try deleting and refetching articles as described above
  - Check FreshRSS protocol for error messages related to the plugin

## Based on:
- [ttrss-af_readability](https://github.com/tt-rss/tt-rss-plugin-af-readability) for Tiny Tiny RSS by Andrew Dolgov
- [xExtension-Readable](https://github.com/printfuck/xExtension-Readable) for FreshRSS by printfuck

[Official FreshRSS documentation](https://freshrss.github.io/FreshRSS/en/developers/03_Backend/05_Extensions.html) on writing extensions.

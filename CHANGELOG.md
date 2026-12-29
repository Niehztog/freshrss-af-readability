# Changelog of the version that uses Readability.php

## 0.9.1 (2026-12-29)

- Articles of websites which use their own HTML elements are displayed correctly. Since version 0.9, quotation marks in them became `&quot;`, and with FreshRSS 1.29, their paragraphs were in reverse order.
- Links that run a script are removed regardless of their capitalisation. FreshRSS 1.29 kept links such as `JavaScript:`.
- Updates the library html5-php, which fixes [security problems](https://github.com/Masterminds/html5-php/security/advisories). Before, a web page could still hide a frame of another site from the extension.

## 0.9 (2026-12-29)

- Emojis are no longer replaced by other characters.
- Pages in encodings other than UTF-8 are read as browsers do. Some of them used to be garbled.
- Articles are cleaned by FreshRSS itself, like the contents of feeds. Before, a web page could add frames of other sites to an article, for example with a fake login form. Videos of the known providers are kept. Links to a section of the page now open the website, and inline SVG graphics are removed.
- Links and images of web servers with a port in their address, such as `http://192.168.1.10:8080`, work.
- A second copy of the extension no longer makes FreshRSS unusable.
- The recommended name of the folder is now `xExtension-Af_Readability`. **If you use it, delete the old folder `af_readability`.**
- The settings page is available in German, warns about unsaved changes and displays names with special characters such as "&" correctly.
- The extension is licensed under the AGPL 3.0.

## 0.8 (2026-12-29)

- Articles are fetched by FreshRSS itself. From version 1.30, it refuses internal addresses, so that a feed cannot use the extension to read pages from your network.
- Links with several parameters are fetched correctly.
- Requires FreshRSS 1.29.

## 0.7 (2026-12-28)

- The headline of the web page is removed if it repeats the title of the article.
- The feed setting "CSS selector of the elements to remove" also applies to the extracted articles.
- Unchanged articles are no longer fetched again on every refresh.

## 0.6 (2026-11-03)

- If a page cannot be fetched, the article keeps the content of the feed, and the log tells the reason.
- Only `http` and `https` addresses are fetched.

## 0.5 (2026-08-11)

- Extracted articles can no longer break the links of the FreshRSS interface.

## 0.4 (2026-06-16)

- Fixes garbled punctuation.

## 0.3 (2026-03-12)

- Relative links and images work after a redirect.
- Pages of up to 2 MB are processed.
- Names of feeds and categories can no longer run scripts on the settings page.
- Updates the libraries.

## 0.2 (2025-09-04)

- Pages are requested with the user agent of FreshRSS.

## 0.1 (2024-12-31)

- First version for FreshRSS.

<?php

use \fivefilters\Readability\Readability;
use \fivefilters\Readability\Configuration;
use \Masterminds\HTML5;

// FreshRSS loads all extension folders, even those of disabled extensions. If there are two copies of this
// one, for example after renaming the folder, declaring the class again would make FreshRSS unusable.
if (!class_exists('Af_ReadabilityExtension', false)) {

require_once __DIR__ . '/vendor/autoload.php';

class Af_ReadabilityExtension extends Minz_Extension
{
	/** Elements to remove along with their content. FreshRSS would keep the text they contain. */
	private const REMOVED_ELEMENTS = ['title', 'template', 'noscript', 'applet'];

	/** Addresses of the video players for which Readability keeps embedded frames. */
	private const VIDEO_URL = '~^(?:https?:)?//(?:www\.)?(?:dailymotion\.com|youtube\.com|youtube-nocookie\.com'
		. '|player\.vimeo\.com|v\.qq\.com|archive\.org|upload\.wikimedia\.org|player\.twitch\.tv)/~i';

	/** The first version whose httpGet() works without a cache file and returns the HTTP status. */
	private const REQUIRED_FRESHRSS_VERSION = '1.29.0';

	/** @var array<int,FreshRSS_Feed> */
	private array $feeds;
	/** @var array<int,FreshRSS_Category> */
	private array $categories;
	/** @var array<int,bool> */
	private array $configFeeds = [];
	/** @var array<int,bool> */
	private array $configCategories = [];
	private bool $configLoaded = false;

	public function init()
	{
		$this->registerTranslates();
		$this->registerHook('entry_before_insert', array($this, 'processArticle'));
		Minz_View::appendStyle($this->getFileUrl('style.css'));
	}

	/**
	 * @throws Minz_PermissionDeniedException
	 */
	public function processArticle(FreshRSS_Entry $article): FreshRSS_Entry
	{
		$this->loadConfigValues();
		$feedId = $article->feedId();
		$feed = $article->feed();

		$categoryId = $feed?->category()?->id();

		if (!array_key_exists($feedId, $this->configFeeds)
			&& (null === $categoryId || !array_key_exists($categoryId, $this->configCategories))
		) {
			return $article;
		}

		$unwantedElements = null === $feed ? '' : $this->getUnwantedElementsXPath($feed);
		// FreshRSS provides the link HTML-encoded, i.e. with "&amp;" between the parameters of the URL.
		$url = htmlspecialchars_decode($article->link(), ENT_QUOTES);
		$extractedContent = $this->extractContent($url, $article->title(), $unwantedElements);

		$contentTest = is_string($extractedContent) ? trim(strip_tags($extractedContent)) : null;

		if (!empty($contentTest)) {
			// FreshRSS detects updated articles by comparing this hash with that of the feed's entry.
			// Setting the content resets it. Unless it is restored, the article counts as updated and
			// is fetched again on every refresh.
			$hash = $article->hash();
			$article->_content((string)$extractedContent);
			$article->_hash($hash);

			// With "CSS selector of the elements to remove" set, FreshRSS keeps the feed's content in
			// this attribute and starts over from it whenever the article is updated or reloaded,
			// which would discard the full text. The attribute has another purpose if FreshRSS's own
			// full content retrieval is enabled as well.
			if ('' === trim($feed?->pathEntries() ?? '')) {
				$article->_attribute('original_content');
			}
		}

		return $article;
	}

	/**
	 * Translates FreshRSS's per-feed option "CSS selector of the elements to remove" to XPath.
	 *
	 * FreshRSS applies that option before the entry_before_insert hook, that is to the content which
	 * this extension replaces. It has to be applied to the extracted article separately.
	 *
	 * @return string an empty string if there is nothing to remove or the selector is not usable.
	 * @throws Minz_PermissionDeniedException
	 */
	private function getUnwantedElementsXPath(FreshRSS_Feed $feed): string
	{
		$selector = trim($feed->attributeString('path_entries_filter') ?? '', ', ');
		if ('' === $selector) {
			return '';
		}

		try {
			// Bundled with FreshRSS, which spells the namespace Gt or GT depending on its version. This
			// only matters to FreshRSS's autoloader, PHP itself ignores the case of loaded classes.
			class_exists('Gt\CssXPath\Translator');
			$expression = (new \GT\CssXPath\Translator($selector, '//'))->asXPath();
		}
		catch(\Throwable $t) {
			$expression = '';
		}

		// Selectors the translator cannot handle mostly result in an invalid expression, for which
		// query() raises a warning and returns false.
		if ('' === $expression || false === @(new DOMXPath(new DOMDocument()))->query($expression)) {
			Minz_Log::warning('af-readability: ignoring unsupported CSS selector of the elements to remove for feed '
				. $feed->name() . ': ' . $selector);
			return '';
		}

		return $expression;
	}

	/** @return array<int,FreshRSS_Feed> */
	public function getFeeds(): array
	{
		return $this->feeds;
	}

	/** @return array<int,FreshRSS_Category> */
	public function getCategories(): array
	{
		return $this->categories;
	}

	/**
	 * @throws Minz_PermissionDeniedException
	*/
	private function loadConfigValues(): void
	{
		if ($this->configLoaded) {
			return;
		}
		if (!class_exists('FreshRSS_Context', false)) {
			Minz_Log::warning('af-readability: FreshRSS_Context class not found');
			return;
		}
		try {
			$userConf = FreshRSS_Context::userConf();
		}
		catch(\Throwable $t) {
			Minz_Log::warning('af-readability: ' . $t->getMessage());
			return;
		}

		$this->configFeeds = $this->readConfigValue($userConf, 'ext_af_readability_feeds');
		$this->configCategories = $this->readConfigValue($userConf, 'ext_af_readability_categories');
		$this->configLoaded = true;
	}

	/** @return array<int,bool> */
	private function readConfigValue(FreshRSS_UserConfiguration $userConf, string $configKey): array
	{
		if('' === $configKey) {
			return [];
		}
		$value = $userConf->attributeString($configKey);
		if ($value == '') {
			return [];
		}

		$decoded = (array)json_decode($value, true);
		$result = [];
		foreach($decoded as $key => $param) {
			$result[(int)$key] = (bool) $param;
		}

		return $result;
	}

	public function getConfigFeeds(int $id): bool
	{
		return array_key_exists($id, $this->configFeeds);
	}

	public function getConfigCategories(int $id): bool
	{
		return array_key_exists($id, $this->configCategories);
	}

	/**
	 * @throws FreshRSS_Context_Exception
	 * @throws Minz_ConfigurationNamespaceException
	 * @throws Minz_PDOConnectionException
	 * @throws Minz_PermissionDeniedException
	 */
	public function handleConfigureAction()
	{
		// FreshRSS also shows the settings of disabled extensions, for which it does not call init().
		$this->registerTranslates();

		$feedDAO = FreshRSS_Factory::createFeedDao();
		$catDAO = FreshRSS_Factory::createCategoryDao();
		$this->feeds = $feedDAO->listFeeds();
		$this->categories = $catDAO->listCategories(true,false);

		if (Minz_Request::isPost()) {
			$configFeeds = [];
			foreach ($this->feeds as $f) {
				if (Minz_Request::paramBoolean("feed_".$f->id())){
					$configFeeds[$f->id()] = true;
				}
			}

			$configCategories = [];
			foreach ($this->categories as $c) {
				if (Minz_Request::paramBoolean("cat_".$c->id())){
					$configCategories[$c->id()] = true;
				}
			}

			FreshRSS_Context::userConf()->_attribute('ext_af_readability_feeds', (string)json_encode($configFeeds));
			FreshRSS_Context::userConf()->_attribute('ext_af_readability_categories', (string)json_encode($configCategories));

			FreshRSS_Context::userConf()->save();
		}

		$this->loadConfigValues();
	}

	/**
	 * @param string $title title of the article as provided by FreshRSS, i.e. HTML-encoded.
	 * @param string $unwantedElements XPath expression, see getUnwantedElementsXPath().
	 * @throws Minz_PermissionDeniedException
	 */
	private function extractContent(string $url, string $title, string $unwantedElements): bool|string|null
	{
		if(empty($url)) {
			return false;
		}

		$download = $this->fetchPage($url);
		if (null === $download) {
			return false;
		}
		[$response, $url, $fetchDiagnostics] = $download;

		try {
			$r = new Readability(new Configuration([
				// Would lose the port of the web server. FreshRSS resolves the URLs, see sanitizeContent().
				'FixRelativeURLs' => false,
			]));

			// Filter the page before Readability processes it: class names and most of the page
			// structure, which selectors usually refer to, are gone afterwards.
			$r->loadHTML($response);
			$page = $r->getDOMDocument(false);
			if (null !== $page) {
				$url = $this->getBaseUrl($page, $url);
				$this->removeElements($page, $unwantedElements);
			}

			if ($r->parse()) {
				$content = $r->getContent();
				if (!is_string($content)) {
					return $content;
				}

				$content = $this->sanitizeContent($content, $url, $title, $unwantedElements);
				if (!is_string($content)) {
					return false;
				}

				// Emit non-ASCII characters as HTML numeric entities so the stored
				// markup is pure ASCII. Readability returns correct UTF-8, but further
				// down the FreshRSS pipeline raw UTF-8 bytes were being re-interpreted
				// as Latin-1 and re-encoded, turning punctuation like ’ and … into
				// "â" followed by invisible control characters (issue #11). Pure-ASCII
				// entities are immune to that and decode correctly in every reader.
				//
				// Must stay after sanitizeContent(): that re-parses the markup, which
				// would decode these entities straight back into raw UTF-8.
				return mb_encode_numericentity($content, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');
			}
		}
		catch(\Throwable $t) {
			Minz_Log::warning('af-readability: unable to extract content from ' . $url
				. ' (' . $fetchDiagnostics . '): ' . $t->getMessage());
			return false;
		}

		return false;
	}

	/**
	 * Downloads the web page of an article.
	 *
	 * The article link comes from the feed. A feed could therefore point the extension at services which
	 * only the server can reach, such as 127.0.0.1 or the metadata service of a cloud provider (SSRF).
	 * FreshRSS's httpGet() prevents this: from version 1.30, it refuses internal addresses that are not in
	 * the internal host allowlist, including those a public website redirects to.
	 *
	 * @param non-empty-string $url
	 * @return array{string,string,string}|null the page in UTF-8, its final URL and a summary of the
	 *                                          response for the log. Null if there is no page.
	 * @throws Minz_PermissionDeniedException
	 */
	private function fetchPage(string $url): ?array
	{
		// Calling httpGet() of an older version fails with an error that aborts the refresh of all feeds.
		if (version_compare(FRESHRSS_VERSION, self::REQUIRED_FRESHRSS_VERSION, '<')) {
			Minz_Log::warning('af-readability: unable to fetch ' . $url . ': FreshRSS '
				. self::REQUIRED_FRESHRSS_VERSION . ' or later is required');
			return null;
		}

		$contentType = '';
		$curlOptions = [
			CURLOPT_HTTPHEADER => [
				'Accept: text/*',
				'Content-Type: text/html'
			],
			CURLOPT_MAXFILESIZE => 1024 * 1024 * 2,
			// From version 1.30, FreshRSS applies the timeout to each redirect separately. Their number
			// therefore also limits how long a slow server can hold up the refresh.
			CURLOPT_TIMEOUT => 15,
			CURLOPT_MAXREDIRS => 4,
			// httpGet() does not return the headers. This is called at the latest when the download is complete.
			CURLOPT_NOPROGRESS => false,
			CURLOPT_PROGRESSFUNCTION => static function (\CurlHandle $ch) use (&$contentType): int {
				$contentType = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
				return 0;
			},
		];

		// FreshRSS converts "html" and "xml" to UTF-8, but not in all cases and without telling whether it did.
		// It returns any type it does not know, such as "page", as sent by the server.
		$response = FreshRSS_http_Util::httpGet($url, null, 'page', [], $curlOptions);
		$status = $response['status'];

		// Before version 1.31.1, FreshRSS does not report too many redirects as a failure.
		if ($response['fail'] || $status < 200 || $status >= 300) {
			// FreshRSS logs why it refuses a request, but not that this extension has made it.
			$reason = $response['error'] ?: ($status > 0 ? 'HTTP ' . $status : 'unknown host or refused by FreshRSS');
			Minz_Log::warning('af-readability: unable to fetch ' . $url . ': ' . $reason);
			if (429 === $status || 503 === $status) {
				// If there was a redirect, it depends on the version of FreshRSS which of the two has to wait.
				$this->endRetryAfter($url);
				$this->endRetryAfter($response['effective_url']);
			}
			return null;
		}

		return [
			$this->ensureUtf8($response['body'], $contentType),
			$response['effective_url'] ?: $url,
			'HTTP ' . $status . ', ' . strlen($response['body']) . ' bytes',
		];
	}

	/**
	 * Allows FreshRSS to contact a server again right away.
	 *
	 * After HTTP 429 or 503, httpGet() makes FreshRSS wait for 25 minutes, or for as long as the server
	 * asks for. From version 1.30.1, this applies to the whole domain: the failure of a single article
	 * would keep all feeds of that server from being refreshed.
	 *
	 * @throws Minz_PermissionDeniedException
	 */
	private function endRetryAfter(string $url): void
	{
		// FreshRSS stores the waiting period per proxy, whose address it normalises from version 1.31.1.
		$curlOptions = FreshRSS_Context::systemConf()->curl_options;
		if (method_exists('FreshRSS_http_Util', 'normalizeProxyOptions')) {
			$curlOptions = FreshRSS_http_Util::normalizeProxyOptions($curlOptions);
		}
		$proxy = $curlOptions[CURLOPT_PROXY] ?? '';

		// There is no method for ending the waiting period, but a date in the past has the same effect.
		FreshRSS_http_Util::setRetryAfter($url, is_string($proxy) ? $proxy : '', 'Thu, 01 Jan 1970 00:00:01 GMT');
	}

	/**
	 * Converts a page to UTF-8, the only encoding which Readability's HTML5 parser can handle.
	 *
	 * Like browsers, this looks for the encoding in the byte order mark, the HTTP header and the page itself,
	 * in this order. UTF-8 is passed through untouched to avoid double-encoding (issue #11).
	 */
	private function ensureUtf8(string $response, string $contentType): string
	{
		if (str_starts_with($response, "\xEF\xBB\xBF")) {
			return $response;
		}

		$charset = '';
		if (str_starts_with($response, "\xFF\xFE") || str_starts_with($response, "\xFE\xFF")) {
			$charset = 'UTF-16';
		} elseif (preg_match('/charset\s*=\s*["\']?([\w\-]+)/i', $contentType, $m)
			// A page is not UTF-16 if its declaration can be read like this.
			|| preg_match('/<meta[^>]+charset\s*=\s*["\']?(?!utf-16)([\w\-]+)/i', $response, $m)
			|| preg_match('/^\s*<\?xml[^>]+encoding\s*=\s*["\'](?!utf-16)([\w\-]+)/i', $response, $m)) {
			// Resolves aliases as browsers do: "iso-8859-1" is windows-1252, for instance.
			$charset = \SimplePie\Misc::encoding($m[1]);
		}
		if ('' === $charset || 'US-ASCII' === $charset) {
			$charset = $this->isMostlyUtf8($response) ? 'UTF-8' : 'windows-1252';
		}
		if ('UTF-8' === $charset) {
			return $response;
		}

		// Returns false for an unknown encoding.
		$converted = \SimplePie\Misc::change_encoding($response, $charset, 'UTF-8');
		return is_string($converted) && '' !== $converted ? $converted : $response;
	}

	/**
	 * Tells whether a page is UTF-8, even if some of its characters are broken.
	 *
	 * A single invalid byte does not make it a page in a legacy encoding: those contain hardly any
	 * sequences of bytes that are valid UTF-8, whereas a UTF-8 page consists of them for the most part.
	 */
	private function isMostlyUtf8(string $response): bool
	{
		$rest = preg_replace('/[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3}/',
			'', $response, -1, $valid);
		return preg_match_all('/[\x80-\xFF]/', $rest ?? '') <= $valid;
	}

	private function removeElements(DOMDocument $document, string $expression): void
	{
		if ('' === $expression) {
			return;
		}

		foreach ($this->getElements(new DOMXPath($document), $expression) as $node) {
			$node->parentNode?->removeChild($node);
		}
	}

	/** @return array<DOMElement> */
	private function getElements(DOMXPath $xpath, string $expression, ?DOMNode $context = null): array
	{
		/** @var DOMNodeList<DOMElement>|false $nodes */
		$nodes = $xpath->query($expression, $context);
		return false === $nodes ? [] : iterator_to_array($nodes);
	}

	/**
	 * Removes the page's own headline, because FreshRSS already displays the title of the article.
	 *
	 * Readability does so as well, but only for the first match on the page. Sites which repeat the
	 * title in an <h1> of the breadcrumb navigation keep their actual headline (issue #13).
	 */
	private function removeRepeatedTitle(DOMXPath $xpath, DOMNode $content, string $title): void
	{
		$nodes = $this->getElements($xpath, './/*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6'
			. ' or self::p[string-length(normalize-space()) > 150]]', $content);

		foreach ($nodes as $node) {
			// The first longer paragraph marks the beginning of the text. From there on, a heading
			// that resembles the title rather belongs to a section of the article.
			if ('p' === $node->nodeName) {
				break;
			}
			if ($this->repeatsTitle($node->textContent, $title)) {
				$node->parentNode?->removeChild($node);
			}
		}
	}

	/**
	 * Tells whether a heading is the title of the article, give or take a kicker or a suffix.
	 */
	private function repeatsTitle(string $heading, string $title): bool
	{
		// Only compare letters and digits. Where the feed has "Kicker: Headline", the page usually has
		// two elements without any punctuation or even whitespace in between.
		$normalize = static fn(string $text): string =>
			mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $text) ?? '');

		$heading = $normalize($heading);
		$title = $normalize(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		if ('' === $heading || '' === $title) {
			return false;
		}

		// Text following the title makes it a different heading ("Version 2.1" / "Version 2.1.3").
		if (!str_contains($title, $heading) && !str_ends_with($heading, $title)) {
			return false;
		}

		// Do not mistake a single word of the title for the title.
		$lengths = [mb_strlen($heading), mb_strlen($title)];
		return 2 * min($lengths) >= max($lengths);
	}

	/**
	 * Returns the URL which the relative links of a page refer to. The page can set it with <base href>.
	 */
	private function getBaseUrl(DOMDocument $page, string $url): string
	{
		$href = (new DOMXPath($page))->evaluate('normalize-space(//base[@href]/@href)');
		$base = is_string($href) && '' !== $href ? \SimplePie\Misc::absolutize_url($href, $url) : false;

		return is_string($base) && preg_match('~^https?://~i', $base) ? $base : $url;
	}

	/**
	 * Removes unwanted elements and the repeated title, and has FreshRSS sanitize the article.
	 *
	 * FreshRSS sanitizes the content of the feed before the entry_before_insert hook, which replaces it.
	 * Without doing the same here, a web page could add its own markup to the reading view.
	 *
	 * @param string $url URL which the relative links of the article refer to.
	 * @return false|string false when the content cannot be sanitized, so that the caller keeps
	 *                      the original feed content instead of storing unsanitized markup.
	 */
	private function sanitizeContent(string $html, string $url, string $title, string $unwantedElements): bool|string
	{
		if ('' === trim($html)) {
			return false;
		}

		try {
			$document = new DOMDocument('1.0', 'UTF-8');
			$html5 = new HTML5(['disable_html_ns' => true, 'target_document' => $document]);
			$fragment = $html5->loadHTMLFragment($html);
			if (!$fragment instanceof DOMDocumentFragment) {
				return false;
			}

			// A DOMDocument holds a single element child, so the fragment is parked in a
			// throwaway wrapper. Only the wrapper's children are serialized back.
			$wrapper = $document->createElement('div');
			$document->appendChild($wrapper);
			$wrapper->appendChild($fragment);

			$xpath = new DOMXPath($document);

			$this->removeElements($document, '//' . implode('|//', self::REMOVED_ELEMENTS));
			// Once more, for selectors that refer to the article as displayed in FreshRSS.
			$this->removeElements($document, $unwantedElements);
			$this->removeRepeatedTitle($xpath, $wrapper, $title);
			$this->unwrapElements($xpath);
			$this->prepareMedia($xpath);

			$sanitized = '';
			foreach ($wrapper->childNodes as $child) {
				$sanitized .= $html5->saveHTML($child);
			}
			$sanitized = FreshRSS_SimplePieCustom::sanitizeHTML($sanitized, $url);
		}
		catch(\Throwable $t) {
			Minz_Log::warning('af-readability: unable to sanitize extracted content: ' . $t->getMessage());
			return false;
		}

		// See prepareMedia()
		$sanitized = preg_replace('/(<iframe (?:[^">]|"[^"]*")*)data-size="(\d+%?)x(\d+)"/', '$1width="$2" height="$3"',
			$sanitized) ?? $sanitized;

		return '' === trim($sanitized) ? false : $sanitized;
	}

	/**
	 * Replaces elements which FreshRSS does not allow, such as custom elements, with their content.
	 *
	 * The sanitizer does so as well, but encodes the text in them twice: readers would see "&quot;" instead of
	 * quotation marks. Before version 1.30, it also reverses the order of their content.
	 */
	private function unwrapElements(DOMXPath $xpath): void
	{
		$allowedElements = (new FreshRSS_SimplePieCustom())->sanitize->allowed_html_elements_with_attributes;
		if ([] === $allowedElements) {
			return;
		}

		// The sanitizer removes these along with their content.
		$allowedElements += array_flip(['script', 'style', 'svg', 'math', 'template', 'annotation', 'annotation-xml',
			'malignmark', 'mglyph']);
		foreach ($this->getElements($xpath, '/*//*') as $element) {
			$parent = $element->parentNode;
			if (null === $parent || isset($allowedElements[$element->nodeName])) {
				continue;
			}
			while (null !== $element->firstChild) {
				$parent->insertBefore($element->firstChild, $element);
			}
			$parent->removeChild($element);
		}
	}

	/**
	 * Prepares embedded videos, images and links for FreshRSS's sanitizer.
	 */
	private function prepareMedia(DOMXPath $xpath): void
	{
		foreach ($this->getElements($xpath, '//iframe') as $frame) {
			// Readability also accepts frames which merely mention a video provider, for instance in a
			// parameter of the URL. Their page could imitate the login form of FreshRSS.
			if (!preg_match(self::VIDEO_URL, trim($frame->getAttribute('src')))) {
				$frame->parentNode?->removeChild($frame);
				continue;
			}

			// The sanitizer removes the size, without which videos are tiny, but not data attributes.
			$size = $frame->getAttribute('width') . 'x' . $frame->getAttribute('height');
			if (preg_match('/^\d+%?x\d+$/', $size)) {
				$frame->setAttribute('data-size', $size);
			}
		}

		// Before version 1.31.1, the sanitizer removes "srcset".
		foreach ($this->getElements($xpath, '//img[@srcset and not(string(@src))]') as $image) {
			if (preg_match('/[^\s,]\S*/', $image->getAttribute('srcset'), $m)) {
				$image->setAttribute('src', rtrim($m[0], ','));
			}
		}

		// Before version 1.30, the sanitizer keeps links that run a script.
		foreach ($this->getElements($xpath, '//a[starts-with(translate(normalize-space(@href), "JAVSCRIPT", "javscript"),'
			. ' "javascript:")]') as $link) {
			$link->removeAttribute('href');
		}
	}
}

} // !class_exists

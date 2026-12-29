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
	/**
	 * Elements that must never survive into stored article content.
	 *
	 * Readability returns the article subtree as-is, and any document-level element that the
	 * scraped page placed inside the body is kept. Because entry_before_insert replaces the
	 * content after FreshRSS has already sanitized the feed, these tags reach the reading view
	 * verbatim. A single <base href> is enough to re-root every relative URL in the FreshRSS UI.
	 *
	 * Embeds (iframe/object/embed) are deliberately absent: Readability already removes them
	 * except for whitelisted video providers, which users expect to keep.
	 */
	private const DISALLOWED_ELEMENTS = [
		// Document-level: hijack the host page's URL resolution, redirect it, restyle it or
		// overwrite its title.
		'base', 'meta', 'link', 'title', 'style',
		// Active content. Readability strips these already; repeated here so the guarantee does
		// not depend on its heuristics.
		'script', 'noscript', 'applet',
		// Framesets replace the document entirely.
		'frame', 'frameset',
		// Inert holders whose contents are never article text.
		'template', 'basefont',
	];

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
				'FixRelativeURLs' => true,
				'OriginalURL' => $url,
			]));

			// Filter the page before Readability processes it: class names and most of the page
			// structure, which selectors usually refer to, are gone afterwards.
			$r->loadHTML($response);
			$page = $r->getDOMDocument(false);
			if (null !== $page) {
				$this->removeElements($page, $unwantedElements);
			}

			if ($r->parse()) {
				$content = $r->getContent();
				if (!is_string($content)) {
					return $content;
				}

				// Must run after parse(): Readability reads <base href> while loading the
				// document and needs it to resolve relative URLs. Stripping it any earlier
				// would silently break every relative link and image in the article.
				$content = $this->sanitizeContent($content, $title, $unwantedElements);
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
				return mb_encode_numericentity($content, [0x80, 0x10FFFF, 0, 0x10FFFF], 'UTF-8');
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
		];

		// The type only affects how FreshRSS processes the page. For "html", it adds a <base> element with the
		// absolute URL of the page, which Readability cannot handle: every relative link and image would
		// break. For "xml", it merely converts the page to UTF-8.
		$response = FreshRSS_http_Util::httpGet($url, null, 'xml', [], $curlOptions);
		$status = $response['status'];

		// Before version 1.31.1, FreshRSS does not report too many redirects as a failure.
		if ($response['fail'] || $status < 200 || $status >= 300) {
			// FreshRSS logs why it refuses a request, but not that this extension has made it.
			$reason = $response['error'] ?: ($status > 0 ? 'HTTP ' . $status : 'unknown host or refused by FreshRSS');
			Minz_Log::warning('af-readability: unable to fetch ' . $url . ': ' . $reason);
			if (429 === $status || 503 === $status) {
				$this->endRetryAfter($response['effective_url'] ?: $url);
			}
			return null;
		}

		return [
			$this->ensureUtf8($response['body']),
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
	 * Normalise fetched markup to UTF-8. Readability's HTML5 parser handles UTF-8
	 * itself (with or without a meta charset) but drops bytes from legacy encodings,
	 * so we only convert when the page declares a non-UTF-8 charset or is not UTF-8.
	 * UTF-8/ASCII is passed through untouched to avoid the UTF-8 -> Latin-1 -> UTF-8
	 * double-encoding that corrupted punctuation (issue #11).
	 */
	private function ensureUtf8(string $response): string
	{
		// httpGet() marks pages it has converted to UTF-8 with a BOM. A meta charset in there may still
		// name the original encoding and must not lead to a second conversion.
		if (str_starts_with($response, "\xEF\xBB\xBF")) {
			return $response;
		}

		$charset = null;
		if (preg_match('/<meta[^>]+charset\s*=\s*["\']?([\w\-]+)/i', $response, $m)
			// httpGet() does not convert pages with an XML declaration.
			|| preg_match('/^\s*<\?xml[^>]+encoding\s*=\s*["\']([\w\-]+)/i', $response, $m)) {
			$charset = strtolower($m[1]);
		} elseif (!$this->isMostlyUtf8($response)) {
			// Before FreshRSS 1.31.1, httpGet() does not convert windows-1252 and iso-8859-1 pages whose
			// charset is only declared in the HTTP header. Browsers assume windows-1252 here, too.
			$charset = 'windows-1252';
		}
		if ($charset === null
			|| in_array($charset, ['utf-8', 'utf8', 'us-ascii', 'ascii'], true)) {
			return $response;
		}
		if (!in_array($charset, array_map('strtolower', mb_list_encodings()), true)) {
			return $response; // unknown charset: leave to Readability rather than risk corruption
		}
		$converted = mb_convert_encoding($response, 'UTF-8', $charset);
		if (!is_string($converted) || $converted === '') {
			return $response;
		}
		// Strip the now-stale meta charset so the HTML5 parser doesn't re-interpret
		// the already-converted UTF-8 bytes with the old encoding.
		$stripped = preg_replace('/<meta[^>]*charset[^>]*>/i', '', $converted);
		return is_string($stripped) ? $stripped : $converted;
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

		/** @var DOMNodeList<DOMElement>|false $nodes */
		$nodes = (new DOMXPath($document))->query($expression);
		if (false !== $nodes) {
			foreach (iterator_to_array($nodes) as $node) {
				$node->parentNode?->removeChild($node);
			}
		}
	}

	/**
	 * Removes the page's own headline, because FreshRSS already displays the title of the article.
	 *
	 * Readability does so as well, but only for the first match on the page. Sites which repeat the
	 * title in an <h1> of the breadcrumb navigation keep their actual headline (issue #13).
	 */
	private function removeRepeatedTitle(DOMXPath $xpath, DOMNode $content, string $title): void
	{
		/** @var DOMNodeList<DOMElement>|false $nodes */
		$nodes = $xpath->query('.//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6'
			. ' or self::p[string-length(normalize-space()) > 150]]', $content);
		if (false === $nodes) {
			return;
		}

		foreach (iterator_to_array($nodes) as $node) {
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
	 * Removes document-level and active elements from extracted content, as well as the elements
	 * the user does not want and the repeated title.
	 *
	 * Operates on the parsed DOM rather than the serialized string: the HTML5 serializer does
	 * not escape '>' inside attribute values, so a regex that chops at the first '>' can turn an
	 * inert attribute value such as <base x="><meta http-equiv=refresh ...">  into a live
	 * element. Parsing keeps attribute values as attribute values.
	 *
	 * FreshRSS sanitizes its own scraped content with FreshRSS_SimplePieCustom::sanitizeHTML(),
	 * which was rejected here because SimplePie's default strip_htmltags list also removes
	 * iframe/object/embed and would drop the video embeds Readability deliberately keeps.
	 *
	 * @return false|string false when the content cannot be sanitized, so that the caller keeps
	 *                      the original feed content instead of storing unsanitized markup.
	 */
	private function sanitizeContent(string $html, string $title, string $unwantedElements): bool|string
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

			$selector = implode(' or ', array_map(
				static fn(string $tag): string => 'self::' . $tag,
				self::DISALLOWED_ELEMENTS
			));
			$nodes = $xpath->query('.//*[' . $selector . ']', $wrapper);
			if (false !== $nodes) {
				// Snapshot first: the node list is live and shrinks as nodes are removed.
				foreach (iterator_to_array($nodes) as $node) {
					$node->parentNode?->removeChild($node);
				}
			}

			// Inline event handlers would execute in the reading view.
			$attributes = $xpath->query('.//@*[starts-with(translate(name(), "ON", "on"), "on")]', $wrapper);
			if (false !== $attributes) {
				foreach (iterator_to_array($attributes) as $attribute) {
					if ($attribute instanceof DOMAttr) {
						$attribute->ownerElement?->removeAttributeNode($attribute);
					}
				}
			}

			// Once more, for selectors that refer to the article as displayed in FreshRSS.
			$this->removeElements($document, $unwantedElements);
			$this->removeRepeatedTitle($xpath, $wrapper, $title);

			$sanitized = '';
			foreach ($wrapper->childNodes as $child) {
				$sanitized .= $html5->saveHTML($child);
			}
		}
		catch(\Throwable $t) {
			Minz_Log::warning('af-readability: unable to sanitize extracted content: ' . $t->getMessage());
			return false;
		}

		return '' === trim($sanitized) ? false : $sanitized;
	}
}

} // !class_exists

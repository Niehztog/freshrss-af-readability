<?php
require_once __DIR__ . "/vendor/autoload.php";

use \fivefilters\Readability\Readability;
use \fivefilters\Readability\Configuration;
use \Masterminds\HTML5;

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

		$ch = curl_init();
		if(false === $ch) {
			return false;
		}
		curl_setopt($ch, CURLOPT_URL, $url);
		// The article link comes from the feed. By default cURL accepts every scheme it was
		// built with, so a feed could point the extension at local files (file://) or at
		// non-HTTP services (gopher://, dict://, ...). This also applies to redirects.
		// The bitmask form is used because CURLOPT_PROTOCOLS_STR does not exist in PHP 8.1.
		curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
		curl_setopt($ch, CURLOPT_USERAGENT, FRESHRSS_USERAGENT);
		curl_setopt($ch, CURLOPT_HTTPHEADER, [
			'Accept: text/*',
			'Content-Type: text/html'
		]);
		curl_setopt($ch, CURLOPT_ACCEPT_ENCODING, '');
		curl_setopt($ch, CURLOPT_TIMEOUT, 15);
		curl_setopt($ch, CURLOPT_MAXFILESIZE, 1024 * 1024 * 2);
		$response = curl_exec($ch);
		if (curl_errno($ch)) {
			// Timeouts, the size limit and DNS/TLS errors would otherwise fail silently.
			Minz_Log::warning('af-readability: unable to fetch ' . $url . ': ' . curl_error($ch));
			return false;
		}
		$url = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) ?: $url;
		$contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
		$contentType = is_string($contentType) ? $contentType : '';
		$httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

		if (!is_string($response)) {
			return false;
		}

		// Summarises the response for the log, so that a page Readability cannot parse can be
		// told apart from a request the site blocked (e.g. "HTTP 403, 5120 bytes, text/html").
		$fetchDiagnostics = 'HTTP ' . $httpCode . ', ' . strlen($response) . ' bytes'
			. ('' !== $contentType ? ', ' . $contentType : '');

		// Error and bot-challenge pages (403, 404, 429, 503, ...) often carry enough text for
		// Readability's fallback to return them as the article, replacing the feed's content
		// with "Checking your browser..." and the like. Keep the feed's content instead.
		if ($httpCode < 200 || $httpCode >= 300) {
			Minz_Log::warning('af-readability: unable to fetch ' . $url . ' (' . $fetchDiagnostics . ')');
			return false;
		}

		$response = $this->ensureUtf8($response, $contentType);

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
	 * Normalise fetched markup to UTF-8. Readability's HTML5 parser handles UTF-8
	 * itself (with or without a meta charset) but drops bytes from legacy encodings,
	 * so we only convert when the page explicitly declares a non-UTF-8 charset.
	 * UTF-8/ASCII is passed through untouched to avoid the UTF-8 -> Latin-1 -> UTF-8
	 * double-encoding that corrupted punctuation (issue #11).
	 */
	private function ensureUtf8(string $response, string $contentType): string
	{
		$charset = null;
		if (preg_match('/charset\s*=\s*["\']?([\w\-]+)/i', $contentType, $m)) {
			$charset = strtolower($m[1]);
		}
		if ($charset === null
			&& preg_match('/<meta[^>]+charset\s*=\s*["\']?([\w\-]+)/i', $response, $m)) {
			$charset = strtolower($m[1]);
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

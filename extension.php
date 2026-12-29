<?php

use Graby\Content;
use Graby\Graby;
use Graby\HttpClient\Plugin\CookiePlugin;
use Graby\SiteConfig\ConfigBuilder;
use Graby\SiteConfig\SiteConfig;
use GuzzleHttp\Psr7\Utils;
use Http\Client\Common\Plugin;
use Http\Client\Common\PluginClient;
use Http\Discovery\Psr18ClientDiscovery;
use Http\Message\CookieJar;
use Http\Promise\Promise;
use \Masterminds\HTML5;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

// FreshRSS loads all extension folders, even those of disabled extensions. If there are two copies of this
// one, for example after renaming the folder, declaring the class again would make FreshRSS unusable.
if (!class_exists('Af_ReadabilityExtension', false)) {

require_once __DIR__ . '/vendor/autoload.php';

class Af_ReadabilityExtension extends Minz_Extension
{
	/** Elements to remove along with their content. FreshRSS would keep the text they contain. */
	private const REMOVED_ELEMENTS = ['title', 'template', 'noscript', 'applet'];

	/** Addresses of the media players for which Graby or Readability keep embedded frames. */
	private const VIDEO_URL = '~^(?:https?:)?//(?:(?:[\w\-]+\.)?(?:dailymotion\.com|youtube\.com|youtu\.be|vimeo\.com'
		. '|soundcloud\.com|giphy\.com|viddler\.com|pornhub\.com|xvideos\.com)|(?:www\.)?(?:youtube-nocookie\.com'
		. '|v\.qq\.com|archive\.org|upload\.wikimedia\.org|player\.twitch\.tv))/~i';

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

		if ($extractedContent instanceof Content) {
			// FreshRSS detects updated articles by comparing this hash with that of the feed's entry.
			// Setting the content resets it. Unless it is restored, the article counts as updated and
			// is fetched again on every refresh.
			$hash = $article->hash();

			// Emit non-ASCII as HTML numeric entities so the stored markup is pure
			// ASCII and survives charset handling further down the FreshRSS pipeline,
			// where raw UTF-8 bytes were being re-interpreted as Latin-1 and re-encoded,
			// turning punctuation like ’ and … into "â" + invisible chars (issue #11).
			$article->_content(mb_encode_numericentity($extractedContent->getHtml(), [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'));
			$article->_hash($hash);

			// With "CSS selector of the elements to remove" set, FreshRSS keeps the feed's content in
			// this attribute and starts over from it whenever the article is updated or reloaded,
			// which would discard the full text. The attribute has another purpose if FreshRSS's own
			// full content retrieval is enabled as well.
			if ('' === trim($feed?->pathEntries() ?? '')) {
				$article->_attribute('original_content');
			}

            $image = $extractedContent->getImage();

            $enclosures = $article->attributeArray('enclosures');
            if(empty($enclosures) && !empty($image)) {
                $ext = strtolower(pathinfo((string)parse_url($image, PHP_URL_PATH), PATHINFO_EXTENSION));
                if(isset(\FreshRSS_extension_Controller::MIME_TYPES[$ext])) {
                    $article->_attribute('enclosures', [
                        [
                            'url' => $extractedContent->getImage(),
                            'medium' => 'image',
                            'type' => \FreshRSS_extension_Controller::MIME_TYPES[$ext],
                        ]
                    ]);
                }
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
	private function extractContent(string $url, string $title, string $unwantedElements): bool|Content
	{
		if(empty($url)) {
			return false;
		}

		try {
			$graby = new Graby([
				// By default, Graby returns a message instead of the article if it cannot extract any content.
				'error_message' => '',
				// FreshRSS filters the article, see sanitizeContent(). Before version 1.28, its filter is a function
				// and less strict. Otherwise, do without the one of Graby, because it loses tables, for example.
				'xss_filter' => function_exists('sanitizeHTML'),
			], $this->createHttpClient(), $this->createConfigBuilder($unwantedElements));
			$result = $graby->fetchContent($url);
		}
		catch(\Throwable $t) {
			Minz_Log::warning('af-readability: unable to extract content from ' . $url . ': ' . $t->getMessage());
			return false;
		}

		// Graby extracts error and bot-challenge pages (403, 404, 429, 503, ...) like any other page.
		// Keep the feed's content instead of replacing it with "Checking your browser..." and the like.
		$response = $result->getEffectiveResponse();
		$status = $response->getResponse()->getStatusCode();
		if ($status < 200 || $status >= 300) {
			// Graby also uses status 500 if there was no response at all, e.g. because of a timeout.
			Minz_Log::warning('af-readability: unable to fetch ' . $url
				. ' (HTTP ' . $status . (500 === $status ? ' or no response' : '') . ')');
			return false;
		}

		$content = $this->sanitizeContent($result->getHtml(), (string)$response->getEffectiveUri(), $title, $unwantedElements);
		if (!is_string($content)) {
			Minz_Log::warning('af-readability: unable to extract content from ' . $url);
			return false;
		}

		return $result->withHtml($content);
	}

	/**
	 * Lets Graby remove the unwanted elements from the page, along with those named by its site configs.
	 *
	 * @param string $unwantedElements XPath expression, see getUnwantedElementsXPath().
	 * @return ConfigBuilder|null null for Graby's default.
	 */
	private function createConfigBuilder(string $unwantedElements): ?ConfigBuilder
	{
		if ('' === $unwantedElements) {
			return null;
		}

		return new class($unwantedElements) extends ConfigBuilder {
			public function __construct(private readonly string $unwantedElements)
			{
				parent::__construct();
			}

			public function buildForHost(string $host, bool $addToCache = true): SiteConfig
			{
				$siteConfig = parent::buildForHost($host, $addToCache);
				// Graby caches this object, so it may already have been extended.
				if (!in_array($this->unwantedElements, $siteConfig->strip, true)) {
					$siteConfig->strip[] = $this->unwantedElements;
				}
				return $siteConfig;
			}
		};
	}

	/**
	 * Creates the same HTTP client as Graby, except that it converts web pages to UTF-8.
	 *
	 * Graby would do so later, but it garbles UTF-8 pages which do not declare their encoding, for example.
	 */
	private function createHttpClient(): PluginClient
	{
		$convertPage = function (ResponseInterface $response): ResponseInterface {
			$contentType = $response->getHeaderLine('Content-Type');
			// Graby also reads PDF files.
			if (1 !== preg_match('~^\s*(?:$|text/|application/(?:xhtml\+)?xml)~i', $contentType)) {
				return $response;
			}
			$page = $this->ensureUtf8((string)$response->getBody(), $contentType);
			return $response->withBody(Utils::streamFor($page))
				->withHeader('Content-Type', (explode(';', $contentType)[0] ?: 'text/html') . '; charset=utf-8');
		};

		return new PluginClient(Psr18ClientDiscovery::find(), [
			new CookiePlugin(new CookieJar()),
			new class($convertPage) implements Plugin {
				public function __construct(private readonly \Closure $convertPage)
				{
				}

				public function handleRequest(RequestInterface $request, callable $next, callable $first): Promise
				{
					return $next($request)->then($this->convertPage);
				}
			},
		]);
	}

	/**
	 * Converts a page to UTF-8.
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
			$this->prepareMedia($xpath, $url);

			$sanitized = '';
			foreach ($wrapper->childNodes as $child) {
				$sanitized .= $html5->saveHTML($child);
			}
			$sanitized = function_exists('sanitizeHTML') ? sanitizeHTML($sanitized, $url)
				: FreshRSS_SimplePieCustom::sanitizeHTML($sanitized, $url);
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
		// Before version 1.28, FreshRSS has no list of allowed elements and is not affected.
		$allowedElements = class_exists('FreshRSS_SimplePieCustom')
			? (new FreshRSS_SimplePieCustom())->sanitize->allowed_html_elements_with_attributes : [];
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
	private function prepareMedia(DOMXPath $xpath, string $url): void
	{
		$frames = $this->getElements($xpath, '//iframe');
		$allowedFrames = self::VIDEO_URL;
		// For some sites, Graby has rules to keep all frames. Only consider those for the address of the page:
		// Graby also applies the ones of Blogger, for instance, if a page merely claims to be made with it.
		if ([] !== $frames && !(new ConfigBuilder())->buildForHost((string)parse_url($url, PHP_URL_HOST))->prune()) {
			$allowedFrames = '~^(?:https?:)?//~i';
		}

		foreach ($frames as $frame) {
			// Graby also accepts frames which merely mention a video provider, for instance in a
			// parameter of the URL. Their page could imitate the login form of FreshRSS.
			if (!preg_match($allowedFrames, trim($frame->getAttribute('src')))) {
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

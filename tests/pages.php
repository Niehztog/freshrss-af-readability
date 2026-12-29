<?php
/**
 * Web pages for run.php, by name. The stored article of each page must contain the strings in "expect", but none
 * of those in "reject". "{host}" stands for the address of the web server.
 */

$text = str_repeat('This sentence is part of the article, and there are enough of them for Readability. ', 10);
$page = static fn(string $content, string $head = '<meta charset="utf-8">', string $headings = ''): string =>
	"<!DOCTYPE html>\n<html><head><title>Page</title>$head</head><body><nav><a href=\"/\">Home</a></nav>"
	. "<article>$headings<p>$text</p>$content<p>$text</p></article></body></html>";

$pages = [
	'links' => [
		'body' => $page('<p><a href="other.html">1</a> <a href="/root.html">2</a> <a href="//example.com/3?a=1&amp;b=2">3</a>'
			. ' <a href="#note">4</a> <a href="javascript:alert(5)">5</a> <a href=" JavaScript:alert(6)">6</a>'
			. ' <img src="photo.jpg" alt="7"></p>'),
		'expect' => ['href="http://{host}/news/other.html"', 'href="http://{host}/root.html"',
			'href="http://example.com/3?a=1&amp;b=2"', '#note"', 'src="http://{host}/news/photo.jpg"'],
		'reject' => ['javascript:', 'JavaScript:', '"other.html', '"#note'],
	],
	'relative base URL' => [
		'body' => $page('<p><a href="other.html">Link</a></p>', '<base href="/archive/2026/">'),
		'expect' => ['href="http://{host}/archive/2026/other.html"'],
	],
	'absolute base URL' => [
		'body' => $page('<p><a href="other.html">Link</a></p>', '<base href="https://example.com:8443/a/">'),
		'expect' => ['href="https://example.com:8443/a/other.html"'],
	],
	'unusable base URL' => [
		'body' => $page('<p><a href="other.html">Link</a></p>', '<base href="javascript:alert(1)">'),
		'expect' => ['href="http://{host}/news/other.html"'],
	],
	'images without src' => [
		'body' => $page('<p><img srcset="small.jpg 320w, large.jpg 1280w" alt="1"></p>'
			. '<p><img class="lazy" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" data-src="lazy.jpg" alt="2"></p>'),
		'expect' => ['src="http://{host}/news/small.jpg"', 'src="http://{host}/news/lazy.jpg"'],
	],
	'videos' => [
		'body' => $page('<iframe width="560" height="315" src="https://www.youtube.com/embed/1" title="a > b"></iframe>'
			. '<iframe width="100%" height="400" src="//player.vimeo.com/video/2"></iframe>'
			. '<iframe src="https://www.dailymotion.com/embed/video/3"></iframe>'),
		'expect' => ['src="https://www.youtube.com/embed/1"', 'width="560" height="315"', 'player.vimeo.com/video/2"',
			'width="100%" height="400"', 'src="https://www.dailymotion.com/embed/video/3"',
			'sandbox="allow-scripts allow-same-origin"'],
		'reject' => ['data-size'],
	],
	'frames imitating a login form' => [
		'body' => $page('<iframe src="https://evil.example/?//www.youtube.com/"></iframe>'
			. '<iframe src="https://www.youtube.com.evil.example/"></iframe>'
			. '<iframe src="https://evil.example/" title="//www.youtube.com/"></iframe>'
			. '<iframe src="https://www.youtube.com/embed/1" srcdoc="&lt;form&gt;Password&lt;/form&gt;"></iframe>'
			// Up to version 2.13.0, html5-php does not recognize this end tag and takes the frame for text.
			. '<noframes>Text</noframes ><iframe src="https://evil.example/"></iframe>'),
		'expect' => ['src="https://www.youtube.com/embed/1"'],
		'reject' => ['evil.example', 'srcdoc', 'Password'],
	],
	'elements that do not belong into an article' => [
		'body' => $page('<p onclick="alert(1)" style="color: red">Clean paragraph</p><title>Other title</title>'
			. '<base href="https://evil.example/"><meta http-equiv="refresh" content="0; url=https://evil.example/">'
			. '<style>* { display: none }</style><script>alert(2)</script><template>Not displayed</template>'
			. '<a title="&gt;&lt;meta http-equiv=refresh&gt;" href="https://example.com/">Link</a>'),
		'expect' => ['<p>Clean paragraph</p>', 'href="https://example.com/"'],
		'reject' => ['alert', 'color: red', 'Other title', '<base', '<meta http-equiv="', '<style', 'display: none',
			'Not displayed'],
	],
	'elements that FreshRSS does not allow' => [
		'body' => $page('<x-note>A "note" on <b>R&amp;D</b></x-note><div><x-box><x-note>It\'s "nested"</x-note></x-box></div>'),
		'expect' => ['A "note" on <b>R&amp;D</b>', 'It\'s "nested"'],
		'reject' => ['<x-'],
	],
	'A headline which the page repeats' => [
		'body' => $page('', '', '<h1>A headline which the page repeats</h1><h2>Another heading</h2>'
			. '<h2>Kicker: A headline which the page repeats</h2>'),
		'expect' => ['Another heading'],
		'reject' => ['A headline which the page repeats'],
	],
	'unwanted elements' => [
		// The selector is part of the feed settings in run.php.
		'body' => $page('<p class="share-bar">Share this article</p><p>Another paragraph</p>'),
		'expect' => ['Another paragraph'],
		'reject' => ['Share this article'],
	],
];

// Pages which cannot be fetched, among others. FreshRSS must neither lose the content of the feed nor stop fetching
// the other pages of this web server.
foreach ([404, 429, 503] as $status) {
	$pages["HTTP $status"] = ['status' => $status, 'body' => $page(''), 'expect' => ['Teaser'], 'reject' => [$text]];
}
$pages['empty page'] = ['body' => '', 'expect' => ['Teaser']];

$russian = 'Ёж съел «яблоко» № 5';
$polish = 'Zażółć gęślą jaźń';
$german = 'Übergröße – „50 €“';
$japanese = '日本語の表示';
$meta = static fn(string $charset): string => '<meta http-equiv="Content-Type" content="text/html; charset=' . $charset . '">';
foreach ([
	// Name, actual encoding, text, charset in the HTTP header, <head>
	['header', 'windows-1251', $russian, 'windows-1251', ''],
	['header in quotes', 'windows-1251', $russian, '"windows-1251"', ''],
	['header followed by a parameter', 'windows-1251', $russian, 'windows-1251; a=b', ''],
	['header: windows-1250', 'windows-1250', $polish, 'windows-1250', ''],
	['header: iso-8859-1, but windows-1252', 'windows-1252', $german, 'ISO-8859-1', ''],
	['header: Shift_JIS', 'SJIS', $japanese, 'Shift_JIS', ''],
	['header: utf-8, meta element: windows-1251', 'UTF-8', $russian, '"utf-8"', $meta('windows-1251')],
	['header: windows-1251, meta element: utf-8', 'windows-1251', $russian, 'windows-1251', $meta('utf-8')],
	['meta element', 'windows-1251', $russian, '', '<meta charset="windows-1251">'],
	['meta element: windows-1250', 'windows-1250', $polish, '', $meta('windows-1250')],
	['meta element: utf-16, but UTF-8', 'UTF-8', $russian, '', $meta('utf-16')],
	['not declared: windows-1252', 'windows-1252', $german, '', ''],
	['not declared: UTF-8', 'UTF-8', "$german $japanese 😀", '', ''],
	['unknown', 'UTF-8', $russian, 'does-not-exist', ''],
] as [$name, $encoding, $sample, $charset, $head]) {
	$pages["encoding: $name"] = [
		'type' => 'text/html' . ('' === $charset ? '' : "; charset=$charset"),
		'body' => (string)iconv('UTF-8', $encoding, $page("<p>$sample</p>", $head)),
		'expect' => [$sample],
	];
}
$pages += [
	'encoding: XML declaration' => [
		'type' => 'application/xhtml+xml',
		'body' => '<?xml version="1.0" encoding="windows-1251"?>' . iconv('UTF-8', 'windows-1251', $page("<p>$russian</p>", '')),
		'expect' => [$russian],
	],
	'encoding: UTF-8 with a broken character' => [
		'type' => 'text/html',
		'body' => $page("<p>$german</p><p>Broken: \xE4</p>", ''),
		'expect' => [$german],
	],
	'encoding: UTF-8 with byte order mark' => [
		'type' => 'text/html; charset=iso-8859-1',
		'body' => "\xEF\xBB\xBF" . $page("<p>$russian</p>", ''),
		'expect' => [$russian],
		'reject' => ["\u{FEFF}"],
	],
	'encoding: UTF-16 with byte order mark' => [
		'type' => 'text/html',
		'body' => "\xFF\xFE" . iconv('UTF-8', 'UTF-16LE', $page("<p>$russian</p>", '')),
		'expect' => [$russian],
		'reject' => ["\u{FEFF}"],
	],
];

return $pages;

<?php
/**
 * Router script for PHP's built-in web server, which provides the feeds and web pages for run.php:
 *
 *     /feed?name=<feed>&target=<host>[&page=<name>]           all pages of pages.php or a single one, each of them
 *                                                             directly at this host as well as redirected to it
 *     /news/page?feed=<feed>&redirect=[<host>]&name=<name>    one of the pages
 */
declare(strict_types=1);

$directory = (string)getenv('TEST_DIRECTORY');
file_put_contents("$directory/requests-{$_SERVER['SERVER_PORT']}", $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND);

$pages = include __DIR__ . '/pages.php';
$host = $_SERVER['HTTP_HOST'];

if (str_starts_with($_SERVER['REQUEST_URI'], '/feed?')) {
	$teaser = is_file("$directory/updated") ? 'Updated teaser' : 'Teaser';
	header('Content-Type: application/rss+xml; charset=utf-8');
	echo '<?xml version="1.0" encoding="utf-8"?><rss version="2.0"><channel><title>Feed</title><link>http://', $host, '/</link>';
	foreach (isset($_GET['page']) ? [$_GET['page']] : array_keys($pages) as $name) {
		foreach (['' => $_GET['target'], $_GET['target'] => $host] as $redirect => $linkHost) {
			$link = "http://$linkHost/news/page?" . http_build_query(['feed' => $_GET['name'], 'redirect' => $redirect, 'name' => $name]);
			echo '<item><title>', $name, '</title><link>', htmlspecialchars($link), '</link>',
				'<guid isPermaLink="false">', $name, '' === $redirect ? ' (direct)' : ' (redirected)', '</guid>',
				'<description>', $teaser, '</description></item>';
		}
	}
	echo '</channel></rss>';
	return;
}

// Requires all parameters, which the link of an article separates with "&amp;".
$page = $pages[$_GET['name'] ?? ''] ?? ['status' => 404, 'body' => ''];
if ('' !== ($_GET['redirect'] ?? '')) {
	header('Content-Type: text/html; charset=utf-7');
	header("Location: http://{$_GET['redirect']}/news/page?" . http_build_query(['redirect' => ''] + $_GET));
	return;
}
http_response_code($page['status'] ?? 200);
// Without this, PHP would add a charset to the header.
ini_set('default_charset', '');
header('Content-Type: ' . ($page['type'] ?? 'text/html; charset=utf-8'));
echo $page['body'];

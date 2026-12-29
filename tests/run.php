<?php
/**
 * Tests the extension in a real FreshRSS:
 *
 *     php tests/run.php <unused copy of FreshRSS> [<folder of the extension>]
 *
 * This installs FreshRSS with an SQLite database in a temporary folder, sets up the extension in the web interface,
 * refreshes feeds of a local web server and checks the stored articles.
 */
declare(strict_types=1);

$freshRss = (string)realpath($argv[1] ?? '');
$extension = (string)realpath($argv[2] ?? dirname(__DIR__));
$installed = "$freshRss/extensions/xExtension-Af_Readability";
$secondCopy = "$freshRss/extensions/af_readability";
if (!is_file("$freshRss/cli/do-install.php") || !is_file("$extension/metadata.json")
	|| is_file("$freshRss/data/config.php") || file_exists($installed) || file_exists($secondCopy)) {
	fwrite(STDERR, "Usage: php tests/run.php <copy of FreshRSS which is not in use> [<folder of the extension>]\n");
	exit(2);
}

$directory = sys_get_temp_dir() . '/af-readability-' . bin2hex(random_bytes(4));
$servers = [];
$failures = 0;
register_shutdown_function(static function () use ($directory, $installed, $secondCopy, &$servers): void {
	array_map('proc_terminate', $servers);
	exec('rm -rf ' . implode(' ', array_map('escapeshellarg', [$directory, $installed, $secondCopy])));
});

function check(string $description, bool $passed, string $details = ''): void
{
	global $failures;
	echo $passed ? 'ok      ' : 'FAILED  ', $description, "\n";
	if (!$passed) {
		$failures++;
		echo '' === $details ? '' : "        $details\n";
	}
}

function copyFolder(string $from, string $to): void
{
	mkdir($to);
	foreach (array_diff((array)scandir($from), ['.', '..', '.git', 'tests']) as $name) {
		exec('cp -R ' . escapeshellarg("$from/$name") . ' ' . escapeshellarg("$to/$name"));
	}
}

/** Runs a command of FreshRSS, which must succeed without PHP reporting any problem with the extension. */
function runCommand(string $script, string ...$options): void
{
	global $freshRss;
	$command = array_map('escapeshellarg', [PHP_BINARY, "$freshRss/cli/$script", ...$options]);
	exec(implode(' ', $command) . ' 2>&1', $output, $exitCode);
	$output = implode("\n", $output);
	check($script, 0 === $exitCode && !preg_match('/Af_Readability|requires PHP/', $output), "exit code $exitCode\n$output");
}

/** Starts PHP's built-in web server and returns its host name and port. */
function startServer(string $root, string ...$router): string
{
	global $servers, $directory;
	$socket = stream_socket_server('tcp://127.0.0.1:0');
	$host = (string)stream_socket_get_name($socket, false);
	fclose($socket);

	$log = ['file', "$directory/servers.log", 'a'];
	$servers[] = proc_open([PHP_BINARY, '-S', $host, '-t', $root, ...$router], [1 => $log, 2 => $log], $pipes);
	for ($i = 0; $i < 100 && false === @stream_socket_client("tcp://$host"); $i++) {
		usleep(50000);
	}
	return $host;
}

/**
 * Requests a page of the web interface, or submits a form if there is any data.
 * @param array<string,string> $data
 */
function browse(string $query, array $data = []): string
{
	global $web;
	static $curl = null, $token = '';
	$curl ??= curl_init();
	curl_setopt_array($curl, [
		CURLOPT_URL => "http://$web/i/?$query",
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_COOKIEFILE => '',
		CURLOPT_HTTPGET => true,
	]);
	if ([] !== $data) {
		curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data + ['_csrf' => $token]));
	}
	$html = (string)curl_exec($curl);
	if (preg_match('/name="_csrf" value="([^"]+)"/', $html, $match)) {
		$token = $match[1];
	}
	return $html;
}

/**
 * Refreshes the feeds, even if FreshRSS has just done so.
 * @return array<string,string> content of the articles, by feed and page
 */
function refresh(PDO $database): array
{
	global $directory;
	$database->exec('UPDATE feed SET lastUpdate = 0');
	array_map('unlink', (array)glob("$directory/data/cache/*.spc"));
	runCommand('actualize-user.php', '--user', 'test');
	return $database->query("SELECT f.name || ': ' || e.guid, e.content FROM entry e JOIN feed f ON f.id = e.id_feed")
		->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** @return list<string> the requested pages of a feed */
function getRequests(string $host, string $feed): array
{
	global $directory;
	$requests = @file("$directory/requests-" . parse_url("http://$host", PHP_URL_PORT)) ?: [];
	return array_values((array)preg_grep('~^/news/page\?feed=' . $feed . '&~', $requests));
}

// The files of the extension
$version = json_decode((string)file_get_contents("$extension/metadata.json"), true)['version'];
preg_match('/^## (\S+)/m', (string)file_get_contents("$extension/CHANGELOG.md"), $match);
check('The changelog describes the version in metadata.json', $version === ($match[1] ?? ''));
$translations = [];
foreach ((array)glob("$extension/i18n/*/ext.php") as $file) {
	$translations[basename(dirname($file))] = (include $file)['af_readability'];
}
foreach ($translations as $language => $translation) {
	check("Translation \"$language\" is complete", array_keys($translation) === array_keys($translations['en']));
}

// Install FreshRSS and the extension
mkdir($directory);
copyFolder("$freshRss/data", "$directory/data");
copyFolder($extension, $installed);
putenv("DATA_PATH=$directory/data");
putenv("TEST_DIRECTORY=$directory");
$host = startServer(__DIR__, __DIR__ . '/server.php');
$internalHost = startServer(__DIR__, __DIR__ . '/server.php');
putenv("INTERNAL_HOST_ALLOWLIST=$host");
// Graby has its own protection of internal addresses, which only allows common ports.
$protection = "$installed/vendor/j0k3r/httplug-ssrf-plugin/src/Options.php";
file_put_contents($protection, str_replace(["'127.0.0.0/8',", "'80', '443', '8080'"],
	['', "'" . parse_url("http://$host", PHP_URL_PORT) . "'"], (string)file_get_contents($protection)));
$web = startServer("$freshRss/p");

preg_match("/FRESHRSS_VERSION = '([^']+)'/", (string)file_get_contents("$freshRss/constants.php"), $match);
$freshRssVersion = $match[1] ?? '';
echo "\nFreshRSS $freshRssVersion, PHP ", PHP_VERSION, "\n";
runCommand('do-install.php', '--default-user', 'test', '--auth-type', 'none', '--db-type', 'sqlite',
	'--environment', 'development', '--base-url', "http://$web/");
runCommand('create-user.php', '--user', 'test', '--language', 'en', '--no-default-feeds');

$feed = static fn(string $name, string $parameters): string =>
	'<outline type="rss" text="' . $name . '" frss:cssFullContentFilter=".share-bar" xmlUrl="'
	. htmlspecialchars("http://$host/feed?name=$name&$parameters") . '"/>';
file_put_contents("$directory/feeds.opml", '<?xml version="1.0" encoding="UTF-8"?>'
	. '<opml version="2.0" xmlns:frss="https://freshrss.org/opml"><head/><body><outline text="Feeds">'
	. $feed('enabled', "target=$host") . $feed('disabled', "target=$host&page=links")
	. $feed('internal', "target=$internalHost&page=links") . '</outline><outline text="50 % &lt;b&gt;">'
	. $feed('category', "target=$host&page=links") . '</outline></body></opml>');
runCommand('import-for-user.php', '--user', 'test', '--filename', "$directory/feeds.opml");
$database = new PDO("sqlite:$directory/data/users/test/db.sqlite");
$feeds = $database->query('SELECT name, id FROM feed')->fetchAll(PDO::FETCH_KEY_PAIR);
$category = $database->query("SELECT category FROM feed WHERE name = 'category'")->fetchColumn();

// Set it up in the web interface
echo "\nSettings\n";
$page = browse('c=extension');
check('FreshRSS lists the extension', str_contains($page, 'Af_Readability'));
browse('c=extension&a=enable', ['e' => 'Af_Readability']);
$selection = ["cat_$category", "feed_{$feeds['enabled']}", "feed_{$feeds['internal']}"];
browse('c=extension&a=configure&e=Af_Readability', array_fill_keys($selection, '1'));
$page = browse('c=extension&a=configure&e=Af_Readability');
preg_match_all('/<input type="checkbox"[^>]*\sname="(\w+)"[^>]*\schecked="checked"/', $page, $match);
sort($match[1]);
check('The selection is saved', $match[1] === $selection, implode(', ', $match[1]));
preg_match('/<link[^>]* href="([^"]+Af_Readability[^"]+)"/', $page, $match);
$style = @file_get_contents("http://$web/i/" . htmlspecialchars_decode($match[1] ?? '', ENT_QUOTES));
check('The style sheet is available', $style === file_get_contents("$extension/static/style.css"));
foreach ($translations as $language => $translation) {
	runCommand('update-user.php', '--user', 'test', '--language', $language);
	$page = browse('c=extension&a=configure&e=Af_Readability');
	check("The settings are displayed in \"$language\"", !str_contains($page, 'ext.af_readability')
		&& !preg_match('~<b>(Warning|Notice|Deprecated|Fatal error)</b>:~', $page)
		&& str_contains($page, sprintf($translation['whole_category'], '50 % &lt;b&gt;')));
}

// Compare the articles
echo "\nArticles\n";
$articles = refresh($database);
$decode = static fn(string $content): string => mb_decode_numericentity($content, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');
foreach (include __DIR__ . '/pages.php' as $name => $page) {
	if (['Teaser'] !== $page['expect']) {
		$page['expect'][] = 'there are enough of them for Readability';
		$page['reject'][] = 'Teaser';
	}
	foreach (["$name (direct)", "$name (redirected)"] as $guid) {
		$content = $articles["enabled: $guid"] ?? '';
		$problems = [];
		foreach ($page['expect'] as $expected) {
			$expected = str_replace('{host}', $host, $expected);
			$problems[] = str_contains($decode($content), $expected) ? '' : "Missing: $expected\n        ";
		}
		foreach ($page['reject'] ?? [] as $unexpected) {
			$problems[] = str_contains($decode($content), $unexpected) ? "Unexpected: $unexpected\n        " : '';
		}
		$problems[] = mb_check_encoding($content, 'ASCII') ? '' : "Contains characters other than ASCII\n        ";
		check($guid, '' === implode('', $problems), implode('', $problems) . $content);
	}
}

echo "\nFeeds\n";
$isFullText = static fn(string $guid): bool => str_contains($articles[$guid] ?? '', 'there are enough of them for Readability');
check('Articles of an enabled category are fetched', $isFullText('category: links (direct)'));
check('Articles of other feeds are not fetched',
	'Teaser' === ($articles['disabled: links (direct)'] ?? '') && [] === getRequests($host, 'disabled'));
if (version_compare($freshRssVersion, '1.30.0', '>=')) {
	check('Internal addresses are not contacted', [] === getRequests($internalHost, 'internal')
		&& !$isFullText('internal: links (direct)') && !$isFullText('internal: links (redirected)'));
}
$log = (string)file_get_contents("$directory/data/users/test/log.txt");
check('The log only mentions pages that cannot be fetched',
	0 === preg_match('/^.*af-readability(?!.*(name=HTTP|name=empty|feed=internal)).*$/m', $log, $match), $match[0] ?? '');

$requests = count(getRequests($host, 'enabled'));
$unchanged = refresh($database);
check('Another refresh does not fetch the articles again',
	$unchanged === $articles && count(getRequests($host, 'enabled')) === $requests);

touch("$directory/updated");
$articles = refresh($database);
check('Articles that the feed has updated are fetched again',
	$isFullText('enabled: links (direct)') && count(getRequests($host, 'enabled')) === 2 * $requests,
	count(getRequests($host, 'enabled')) . " instead of 2 * $requests requests: {$articles['enabled: links (direct)']}");

copyFolder($installed, $secondCopy);
check('FreshRSS works with two copies of the extension',
	refresh($database) === $articles && str_contains(browse('c=extension'), 'Af_Readability'));

echo "\n", 0 === $failures ? 'All tests passed' : "$failures tests failed", "\n";
exit(0 === $failures ? 0 : 1);

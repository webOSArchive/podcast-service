<?php
/* Podcast directory pages for Apple Newton browsers (Courier, NetHopper, Newt's Cape).
 *
 *   newton.php              home: topics, restored podcasts, search
 *   newton.php?q=words      search results
 *   newton.php?f=FEED       a podcast and its episodes (FEED is the base64url feed URL, as in tiny.php)
 *   newton.php?f=FEED&s=10  ... starting from episode 10
 *   newton.php?f=FEED&e=3   the notes of episode 3 (&p=2 for the second page)
 *
 * Reads from search.php and tiny.php over HTTP, like index.php does.
 *
 * What the Courier browser needs:
 *   - No forms, images, tables or CSS. The search form is for the other browsers;
 *     in Courier, type the address with ?q= instead.
 *   - Links must start with "/": it resolves other relative links wrongly.
 *   - It doesn't decode "&amp;" in links, so newton_link() writes a plain "&".
 *   - It drops a word after about 500 characters of text without a style change,
 *     so newton_text() adds an empty <b></b> before that.
 *   - It finds pages in its cache by the first 39 characters of the address, and
 *     "http://podcasts.webosarchive.org/newton" has 39: it would show the same page
 *     for every link. So links start with a code that differs from page to page,
 *     /nCODE?f=..., which the web server turns into newton.php?k=CODE&f=... (see
 *     sync-deploy/nginx-newton.conf.snippet). The code only has to differ, it is never
 *     looked up. Start at /newton to get these links; newton.php itself uses
 *     ordinary ones, so it works without the rewrite in browsers other than Courier.
 *   - Plain ASCII, and small pages: a few KB, a screen or three.
 */
include ("common.php");

const NEWTON_EPISODES = 10;       // episodes per page
const NEWTON_RESULTS = 12;        // search results
const NEWTON_NOTES = 1500;        // characters of episode notes per page
const NEWTON_MAX_EPISODES = 500;  // tiny.php's own limit

$self = $_SERVER['SCRIPT_NAME'];
$short = isset($_GET['k']);       // we came through the rewrite, so short links work

// Where search.php and tiny.php are. PODCAST_SERVICE_BASE is for testing.
$base = getenv('PODCAST_SERVICE_BASE');
if (!$base) {
	$secure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on';
	$base = ($secure ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'] . rtrim(dirname($self), "/");
}

function newton_fetch($url) {
	$context = stream_context_create(['http' => ['timeout' => 40]]);
	return @file_get_contents($url, false, $context, 0, 10 * 1024 * 1024);
}

// Any text or HTML to plain ASCII text, paragraphs separated by newlines
function newton_ascii($html) {
	$s = preg_replace('/<(script|style)\b.*?<\/\1>/is', '', (string) $html);
	$s = preg_replace('/<(br|\/p|\/div|\/li|\/h[1-6])\b[^>]*>/i', "\n", $s);
	$s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	$s = strtr($s, [
		"\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"',
		"\u{2013}" => "-", "\u{2014}" => "--", "\u{2026}" => "...", "\u{2022}" => "*",
		"\u{00A0}" => " ", "\u{00A9}" => "(c)", "\u{00AE}" => "(R)", "\u{2122}" => "(TM)",
	]);
	// accented letters to plain ones, by way of their entity names (&eacute; -> e)
	$s = htmlentities($s, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
	$s = preg_replace('/&([A-Za-z]{1,2})(acute|grave|circ|uml|tilde|cedil|ring|slash|caron|lig);/', '$1', $s);
	$s = html_entity_decode($s, ENT_NOQUOTES, 'UTF-8');
	$s = preg_replace('/[^\x0A\x20-\x7E]+/', ' ', $s);
	$s = preg_replace('/ {2,}/', ' ', $s);
	return trim(preg_replace('/\s*\n\s*/', "\n", $s));
}

function newton_short($text, $length) {
	$text = str_replace("\n", " ", $text);
	if (strlen($text) <= $length) return $text;
	return rtrim(substr(wordwrap($text, $length, "\n", true), 0, strpos(wordwrap($text, $length, "\n", true), "\n"))) . "...";
}

// Plain text to HTML, with a style change often enough for Courier
function newton_text($text) {
	$out = '';
	foreach (explode("\n", $text) as $paragraph) {
		if ($paragraph === '') continue;
		$lines = explode("\n", wordwrap($paragraph, 300, "\n", true));
		$out .= '<p>' . implode(' <b></b>', array_map('newton_html', $lines)) . "</p>\n";
	}
	return $out;
}

function newton_html($text) {
	return htmlspecialchars($text, ENT_COMPAT, 'UTF-8');
}

function newton_folder($path) {
	return rtrim(dirname($path), '/') . '/';
}

function newton_link($params, $text) {
	global $self, $short;
	$query = http_build_query($params, '', '&');
	$path = $self;
	if ($short) {
		// 5 characters 0-9a-v, also for the home page: typed searches share
		// their first 39 characters with /newton and would replace it in the cache
		$code = str_pad(base_convert(substr(md5($query), 0, 10), 16, 32), 8, '0', STR_PAD_LEFT);
		$path = newton_folder($self) . 'n' . substr($code, -5);
	}
	// http_build_query() escapes everything but the "&" between parameters
	return '<a href="' . $path . ($params ? '?' . $query : '') . '">'
		. newton_html($text) . '</a>';
}

// Split notes into pages, at the end of a line or a word
function newton_pages($text, $size) {
	$pages = [];
	while (strlen($text) > $size) {
		$cut = strrpos(substr($text, 0, $size), "\n");
		if ($cut === false || $cut < $size / 2) $cut = strrpos(substr($text, 0, $size), " ");
		if ($cut === false || $cut < $size / 2) $cut = $size;
		$pages[] = trim(substr($text, 0, $cut));
		$text = trim(substr($text, $cut));
	}
	$pages[] = $text;
	return $pages;
}

function newton_send($title, $body, $status = 200) {
	$html = "<html><head><title>" . newton_html($title) . "</title></head>\n<body>\n" . $body . "</body></html>\n";
	http_response_code($status);
	header('Content-Type: text/html');
	header('Content-Length: ' . strlen($html));
	echo $html;
	exit;
}

function newton_error($message, $status) {
	newton_send("Podcasts", "<h2>Sorry</h2>\n" . newton_text($message) . "<p>" . newton_link([], "Podcasts home") . "</p>\n", $status);
}

function newton_param($name) {
	return isset($_GET[$name]) && is_string($_GET[$name]) ? $_GET[$name] : null;
}

// ---- Search results

if (newton_param('q') !== null) {
	$query = validate_search_query(newton_param('q'));
	if ($query === '') newton_error("Please search for some letters or numbers.", 400);
	$found = json_decode((string) newton_fetch($base . "/search.php?max=" . NEWTON_RESULTS . "&q=" . urlencode($query)), true);
	if (!isset($found['feeds'])) newton_error("The search did not answer. Please try again later.", 502);

	$body = "<h2>" . newton_html($query) . "</h2>\n";
	foreach (array_slice($found['feeds'], 0, NEWTON_RESULTS) as $feed) {
		if (empty($feed['url'])) continue;
		$name = newton_short(newton_ascii($feed['title'] ?? ''), 70);
		$body .= "<p>" . newton_link(['f' => base64url_encode($feed['url'])], $name !== '' ? $name : 'Untitled') . "<br>\n"
			. newton_html(newton_short(newton_ascii($feed['description'] ?? ''), 90)) . "</p>\n";
	}
	if (!$found['feeds']) $body .= "<p>Nothing found.</p>\n";
	newton_send("Search: " . $query, $body . "<p>" . newton_link([], "Podcasts home") . "</p>\n");
}

// ---- A podcast, or the notes of one episode

if (newton_param('f') !== null) {
	$feed = newton_param('f');
	if (!validate_url((string) base64url_decode($feed))) newton_error("That is not a podcast address.", 400);
	$episode = newton_param('e') === null ? null : validate_numeric_input(newton_param('e'), 1, NEWTON_MAX_EPISODES);
	$start = validate_numeric_input(newton_param('s') ?? 1, 1, NEWTON_MAX_EPISODES);
	// one more than shown, to know whether there are more
	$max = min(NEWTON_MAX_EPISODES, $episode === null ? $start + NEWTON_EPISODES : $episode);

	libxml_use_internal_errors(true);
	$xml = newton_fetch($base . "/tiny.php?max=" . $max . "&url=" . urlencode($feed));
	$rss = $xml ? simplexml_load_string($xml) : false;
	if (!$rss || !isset($rss->channel)) newton_error("This podcast could not be loaded.", 502);
	$channel = $rss->channel;
	$name = newton_short(newton_ascii($channel->title), 70);
	$items = [];
	foreach ($channel->item as $item) $items[] = $item;

	if ($episode !== null) {
		if (!isset($items[$episode - 1])) newton_error("There is no such episode.", 404);
		$item = $items[$episode - 1];
		$itunes = $item->children('http://www.itunes.com/dtds/podcast-1.0.dtd');
		$pages = newton_pages(newton_ascii($item->description), NEWTON_NOTES);
		$page = validate_numeric_input(newton_param('p') ?? 1, 1, count($pages));
		$title = newton_short(newton_ascii($item->title), 120);

		$body = "<h2>" . newton_html($title) . "</h2>\n";
		$when = strtotime((string) $item->pubDate);
		$facts = $when ? date('j M Y', $when) : '';
		if ((string) $itunes->duration !== '') $facts .= ($facts ? ', ' : '') . newton_duration((string) $itunes->duration);
		if ($facts) $body .= "<p>" . newton_html($facts) . "</p>\n";
		$body .= newton_text($pages[$page - 1] !== '' ? $pages[$page - 1] : 'No notes for this episode.');
		if ($page < count($pages))
			$body .= "<p>" . newton_link(['f' => $feed, 'e' => $episode, 'p' => $page + 1], "More (" . ($page + 1) . " of " . count($pages) . ")") . "</p>\n";
		$from = intdiv($episode - 1, NEWTON_EPISODES) * NEWTON_EPISODES + 1;
		$body .= "<p>" . newton_link($from > 1 ? ['f' => $feed, 's' => $from] : ['f' => $feed], $name) . "<br>\n"
			. newton_link([], "Podcasts home") . "</p>\n";
		newton_send($title, $body);
	}

	$body = "<h2>" . newton_html($name) . "</h2>\n";
	if ($start == 1) $body .= newton_text(newton_short(newton_ascii($channel->description), 280));
	foreach (array_slice($items, $start - 1, NEWTON_EPISODES) as $i => $item) {
		$when = strtotime((string) $item->pubDate);
		$title = newton_short(newton_ascii($item->title), 70);
		$body .= "<p>" . newton_link(['f' => $feed, 'e' => $start + $i], $title !== '' ? $title : 'Untitled')
			. ($when ? "<br>\n" . date('j M Y', $when) : '') . "</p>\n";
	}
	if (count($items) < $start) $body .= "<p>No more episodes.</p>\n";
	if (count($items) >= $start + NEWTON_EPISODES)
		$body .= "<p>" . newton_link(['f' => $feed, 's' => $start + NEWTON_EPISODES], "Older episodes") . "</p>\n";
	newton_send($name, $body . "<p>" . newton_link([], "Podcasts home") . "</p>\n");
}

function newton_duration($duration) {
	if (!ctype_digit($duration)) return $duration;    // already h:mm:ss
	return max(1, (int) round($duration / 60)) . " min";
}

// ---- Home

include ("restorations.php");
$body = "<h2>Podcasts</h2>\n<p>";
$topics = ["News", "Technology", "Retro computing", "Apple", "Science", "History", "Music", "Comedy", "Stories", "Books"];
foreach ($topics as $topic) $body .= newton_link(['q' => strtolower($topic)], $topic) . "<br>\n";
$body .= "</p>\n<h3>Restored podcasts</h3>\n<p>";
foreach ($restorations as $restored)
	$body .= newton_link(['f' => base64url_encode($restored['url'])], newton_short(newton_ascii($restored['title']), 70)) . "<br>\n";
$address = $_SERVER['HTTP_HOST'] . ($short ? newton_folder($self) . 'newton' : $self);
$body .= "</p>\n<h3>Search</h3>\n"
	. "<p>Go to this address, with your own words at the end:<br>\n" . newton_html($address) . "?q=words</p>\n"
	. "<form method=\"get\" action=\"" . newton_html($self) . "\"><input type=\"text\" name=\"q\"> <input type=\"submit\" value=\"Search\"></form>\n";
newton_send("Newton Podcasts", $body);

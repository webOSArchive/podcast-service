<?php
// Shared by newton.php (pages for browsers) and newtonapp.php (data for the podcast app).

// Where search.php and tiny.php are. PODCAST_SERVICE_BASE is for testing.
$base = getenv('PODCAST_SERVICE_BASE');
if (!$base) {
	$secure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on';
	$base = ($secure ? "https" : "http") . "://" . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), "/");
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

function newton_param($name) {
	return isset($_GET[$name]) && is_string($_GET[$name]) ? $_GET[$name] : null;
}

function newton_duration($duration) {
	if (!ctype_digit($duration)) return $duration;    // already h:mm:ss
	return max(1, (int) round($duration / 60)) . " min";
}

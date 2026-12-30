<?php
/* Data for the Newton podcast app: plain ASCII text and IMA sound, over plain HTTP.
 *
 *   ?a=restored              restored podcasts            FEED  title  (empty)
 *   ?a=search&q=words        search results               FEED  title  description
 *   ?a=feed&f=FEED[&s=11]    a podcast's episodes; the first line is
 *                            title  number of the next older episode, or 0
 *                            and the others             AUDIO  title  date  seconds
 *   ?a=notes&f=FEED&e=3      the notes of episode 3, as text
 *   ?a=play&u=AUDIO[&q=clear] get an episode ready to play. Answers at once; ask again until
 *                            it says "ready" or "failed":
 *                            state  ID  seconds ready so far  total seconds, or 0  message
 *   ?a=audio&i=ID&s=60&l=10  the sound from second 60, at most 10 seconds
 *
 * Fields are separated by tabs, lines end with a line feed. FEED and AUDIO are base64url
 * addresses, as in tiny.php and mp3.php. Text is padded with empty lines to 1 KB.
 * Connections can end early, so every answer, sound too, ends with a line feed: the app
 * asks again when that is missing.
 *
 * The sound is IMA ADPCM as QuickTime has it (34 bytes for 64 samples), mono, which
 * Newton OS 2.1 plays with its built-in codec. There are two qualities:
 *   light  10752 samples, 168 blocks, 5712 bytes per second; about 20 MB per hour
 *   clear  21504 samples, 336 blocks, 11424 bytes per second; IDs start with "c"
 * The Newton's own rate is 21600, so more would be wasted. (GSM would be smaller
 * still, but garbles anything that isn't one clear voice.) newton-encode.sh makes it, in
 * the background; the app may start playing while the state is still "converting".
 *
 * The files live in cache/ and start with "newton-". podcast-cleanup.sh removes what
 * hasn't changed for 90 minutes, so requests for sound touch the file they read.
 */
include ("common.php");
include ("newtonfuncs.php");

const APP_RESULTS = 15;
const APP_EPISODES = 15;
const APP_MAX_EPISODES = 500;      // tiny.php's own limit
const APP_NOTES = 3000;            // characters
const APP_SECOND = 5712;           // bytes of sound, twice that when clear
const APP_MAX_SECONDS = 30;        // per request
const APP_MAX_JOBS = 4;            // conversions at the same time

function app_send($body, $status = 200, $type = 'text/plain') {
	// The app reads a first block of 1024 bytes in one go: there must be that much
	if ($type === 'text/plain') $body = str_pad($body, 1024, "\n");
	http_response_code($status);
	header('Content-Type: ' . $type);
	header('Content-Length: ' . strlen($body));
	header('Cache-Control: no-store');
	echo $body;
	exit;
}

function app_error($message, $status) {
	app_send($message . "\n", $status);
}

function app_line(...$fields) {
	return implode("\t", array_map(fn($f) => str_replace(["\t", "\r", "\n"], ' ', (string) $f), $fields)) . "\n";
}

function app_seconds($duration) {
	$duration = trim($duration);
	if (!preg_match('/^\d+(:\d+){0,2}$/', $duration)) return 0;
	return array_reduce(explode(':', $duration), fn($total, $part) => $total * 60 + (int) $part, 0);
}

// The items of a feed, as many as $max
function app_feed($max) {
	global $base;
	$feed = (string) newton_param('f');
	if (!validate_url((string) base64url_decode($feed))) app_error("That is not a podcast address.", 400);
	libxml_use_internal_errors(true);
	$xml = newton_fetch($base . "/tiny.php?max=" . $max . "&url=" . urlencode($feed));
	$rss = $xml ? simplexml_load_string($xml) : false;
	if (!$rss || !isset($rss->channel)) app_error("This podcast could not be loaded.", 502);
	return $rss->channel;
}

// tiny.php gives addresses like http://host/mp3.php?BASE64: get back to the original
function app_audio_url($code) {
	$url = (string) base64url_decode($code);
	$parts = parse_url($url);
	if (isset($parts['query'], $parts['path']) && basename($parts['path']) === 'mp3.php') {
		$inner = (string) base64url_decode(preg_replace('/^url=/', '', $parts['query']));
		if (validate_url($inner)) return $inner;
	}
	return $url;
}

function app_second($id) {
	return $id[0] === 'c' && strlen($id) === 33 ? 2 * APP_SECOND : APP_SECOND;
}

function app_job_file($id, $extension) {
	return __DIR__ . '/cache/newton-' . $id . '.' . $extension;
}

// Where the sound starts in an AIFF file: after the header of its SSND chunk. 0: not there yet
function app_sound_start($file) {
	$at = strpos((string) @file_get_contents($file, false, null, 0, 4096), 'SSND');
	return $at === false ? 0 : $at + 16;
}

// The state file is "state<tab>total seconds<tab>message", written by newton-encode.sh
function app_state($id) {
	$sound = app_job_file($id, 'aifc');
	$state = explode("\t", trim((string) @file_get_contents(app_job_file($id, 'state'))));
	clearstatcache();
	$start = is_file($sound) ? app_sound_start($sound) : 0;
	$ready = $start ? intdiv(max(0, filesize($sound) - $start), app_second($id)) : 0;
	return ['state' => $state[0], 'total' => (int) ($state[1] ?? 0), 'message' => $state[2] ?? '', 'ready' => $ready];
}

switch (newton_param('a')) {

case 'restored':
	include ("restorations.php");
	$body = '';
	foreach ($restorations as $restored)
		$body .= app_line(base64url_encode($restored['url']), newton_short(newton_ascii($restored['title']), 70), '');
	app_send($body);

case 'search':
	$query = validate_search_query((string) newton_param('q'));
	if ($query === '') app_error("Please search for some letters or numbers.", 400);
	$found = json_decode((string) newton_fetch($base . "/search.php?max=" . APP_RESULTS . "&q=" . urlencode($query)), true);
	if (!isset($found['feeds'])) app_error("The search did not answer. Please try again later.", 502);
	$body = '';
	foreach (array_slice($found['feeds'], 0, APP_RESULTS) as $feed) {
		if (empty($feed['url'])) continue;
		$title = newton_short(newton_ascii($feed['title'] ?? ''), 70);
		$body .= app_line(base64url_encode($feed['url']), $title !== '' ? $title : 'Untitled',
			newton_short(newton_ascii($feed['description'] ?? ''), 80));
	}
	app_send($body);

case 'feed':
	$start = validate_numeric_input(newton_param('s') ?? 1, 1, APP_MAX_EPISODES);
	$channel = app_feed(min(APP_MAX_EPISODES, $start + APP_EPISODES));    // one more, to know whether there are more
	$body = '';
	$number = 0;
	foreach ($channel->item as $item) {
		$number++;
		if ($number < $start || $number >= $start + APP_EPISODES) continue;
		$itunes = $item->children('http://www.itunes.com/dtds/podcast-1.0.dtd');
		$when = strtotime((string) $item->pubDate);
		$audio = isset($item->enclosure) ? (string) $item->enclosure['url'] : '';
		$title = newton_short(newton_ascii($item->title), 90);
		$body .= app_line($audio !== '' ? base64url_encode(app_audio_url(base64url_encode($audio))) : '',
			$title !== '' ? $title : 'Untitled', $when ? date('j M Y', $when) : '', app_seconds((string) $itunes->duration));
	}
	$next = $number >= $start + APP_EPISODES ? $start + APP_EPISODES : 0;
	app_send(app_line(newton_short(newton_ascii($channel->title), 70), $next) . $body);

case 'notes':
	$episode = validate_numeric_input(newton_param('e') ?? 1, 1, APP_MAX_EPISODES);
	$channel = app_feed($episode);
	if (!isset($channel->item[$episode - 1])) app_error("There is no such episode.", 404);
	$pages = newton_pages(newton_ascii($channel->item[$episode - 1]->description), APP_NOTES);
	app_send(($pages[0] !== '' ? $pages[0] : 'No notes for this episode.') . (count($pages) > 1 ? " ..." : '') . "\n");

case 'play':
	$url = app_audio_url((string) newton_param('u'));
	if (!validate_url($url)) app_error("That is not an episode address.", 400);
	$clear = newton_param('q') === 'clear';
	$id = ($clear ? 'c' : '') . md5($url);
	if (!is_dir(__DIR__ . '/cache')) mkdir(__DIR__ . '/cache', 0755, true);
	$job = app_state($id);
	$stateFile = app_job_file($id, 'state');
	// Start when there is nothing yet, when it failed a while ago, or when a running
	// conversion died: a live one updates its state file at least every few seconds.
	$age = is_file($stateFile) ? time() - filemtime($stateFile) : PHP_INT_MAX;
	$usable = $job['state'] === 'ready' && $job['ready'] > 0;
	if (!$usable && $age > ($job['state'] === 'failed' ? 30 : 60)) {
		$running = 0;
		foreach (glob(app_job_file('*', 'state')) as $file)
			if (time() - filemtime($file) < 60 && preg_match('/^(loading|converting)\t/', (string) @file_get_contents($file))) $running++;
		if ($running >= APP_MAX_JOBS) app_send(app_line('loading', $id, 0, 0, 'Waiting for other listeners'));
		@unlink(app_job_file($id, 'aifc'));
		file_put_contents($stateFile, app_line('loading', 0, ''));
		$have = __DIR__ . '/cache/' . md5($url) . '.mp3';      // mp3.php's copy, if it has a whole one
		$known = is_file($have) && filesize($have) > 0 && time() - filemtime($have) > 60 ? $have : '';
		exec('/bin/bash ' . escapeshellarg(__DIR__ . '/newton-encode.sh') . ' ' . escapeshellarg($url) . ' '
			. escapeshellarg(app_job_file($id, '')) . ' ' . escapeshellarg($known) . ($clear ? ' 21504' : ' 10752') . ' > /dev/null 2>&1 &');
		$job = app_state($id);
	}
	if ($usable) {
		@touch($stateFile);
		@touch(app_job_file($id, 'aifc'));
	}
	app_send(app_line($job['state'], $id, $job['ready'], $job['state'] === 'ready' ? $job['ready'] : $job['total'], $job['message']));

case 'audio':
	$id = (string) newton_param('i');
	if (!preg_match('/^c?[0-9a-f]{32}$/', $id)) app_error("That is not an episode.", 400);
	$from = validate_numeric_input(newton_param('s') ?? 0, 0, 360000);
	$length = validate_numeric_input(newton_param('l') ?? 10, 1, APP_MAX_SECONDS);
	$sound = app_job_file($id, 'aifc');
	if (!is_file($sound)) app_error("Please open the episode again.", 404);
	$job = app_state($id);
	if ($from >= $job['ready']) app_error($job['state'] === 'ready' ? "The end." : "Not converted yet.", $job['state'] === 'ready' ? 416 : 503);
	if ($job['state'] === 'ready') {
		@touch($sound);
		@touch(app_job_file($id, 'state'));
	}
	$bytes = min($length, $job['ready'] - $from) * app_second($id);
	app_send(file_get_contents($sound, false, null, app_sound_start($sound) + $from * app_second($id), $bytes) . "\n", 200, 'audio/x-adpcm');

default:
	app_error("What would you like?", 400);
}

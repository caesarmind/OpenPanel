<?php
/*
Plugin Name: OpenPanel Migrate
Description: Lets OpenPanel copy this site to a new server. It only answers requests that carry the key OpenPanel made for this move, stops working on __EXPIRES_DATE__ and deletes itself when the move is done.
Version: 1.1.0
Author: OpenPanel
License: GPLv2 or later
*/

if (!defined('ABSPATH')) {
	exit;
}

define('OPM_HASH', '__TOKEN_HASH__');
define('OPM_EXPIRES', __EXPIRES__);
define('OPM_BASENAME', 'openpanel-migrate/openpanel-migrate.php');

// requests are handled while plugins load, before REST, other plugins or the theme can get in the way
if (isset($_POST['openpanel_migrate'])) {
	opm_handle();
} else {
	opm_maintenance_check();
}

// an expired copy left behind removes itself the next time someone opens wp-admin
if (time() > OPM_EXPIRES) {
	add_action('admin_init', 'opm_remove_self');
}

function opm_handle()
{
	opm_ini_set('display_errors', '0');
	while (ob_get_level()) {
		if (!@ob_end_clean()) {
			break;
		}
	}
	$token = isset($_POST['token']) ? (string) $_POST['token'] : '';
	if (time() > OPM_EXPIRES || !hash_equals(OPM_HASH, hash('sha256', $token))) {
		opm_json(403, array('error' => 'invalid or expired key'));
	}
	register_shutdown_function('opm_fatal');
	if (opm_can('ignore_user_abort')) {
		@ignore_user_abort(false);
	}
	$p = array();
	if (isset($_POST['p'])) {
		$p = json_decode(base64_decode((string) $_POST['p']), true);
		if (!is_array($p)) {
			$p = array();
		}
	}
	opm_limits($p);
	$gz = !empty($p['gz']) && opm_can('gzencode');
	switch ((string) $_POST['openpanel_migrate']) {
		case 'info':
			opm_json(200, opm_info($p));
		case 'sums':
			opm_json(200, opm_sums(isset($p['tables']) ? (array) $p['tables'] : array()));
		case 'list':
			opm_json(200, opm_list(isset($p['cursor']) ? (string) $p['cursor'] : '', isset($p['limit']) ? max(50, min(5000, (int) $p['limit'])) : 5000));
		case 'files':
			opm_send(opm_files(isset($p['paths']) ? (array) $p['paths'] : array()), $gz);
		case 'chunk':
			opm_chunk(isset($p['path']) ? (string) $p['path'] : '', isset($p['offset']) ? (int) $p['offset'] : 0, isset($p['len']) ? (int) $p['len'] : 8388608);
		case 'config':
			opm_send(opm_config(!empty($p['built'])), false);
		case 'tables':
			opm_json(200, opm_tables());
		case 'schema':
			opm_json(200, opm_schema(isset($p['table']) ? (string) $p['table'] : ''));
		case 'rows':
			opm_send(opm_rows(isset($p['table']) ? (string) $p['table'] : '', isset($p['cursor']) ? $p['cursor'] : null, $p), $gz);
		case 'cell':
			opm_send(opm_cell($p), $gz);
		case 'count':
			opm_json(200, opm_count(isset($p['table']) ? (string) $p['table'] : ''));
		case 'maintenance':
			opm_json(200, opm_maintenance(!empty($p['on']), isset($p['minutes']) ? (int) $p['minutes'] : 120));
		case 'cleanup':
			delete_option('opm_maintenance_until');
			opm_remove_self();
			opm_json(200, array('removed' => true));
	}
	opm_json(400, array('error' => 'unknown action'));
}

// on PHP 8 calling a function the host turned off is a fatal error, so everything a host might turn off is checked first
function opm_can($fn)
{
	static $off = null;
	if ($off === null) {
		$off = function_exists('ini_get') ? array_map('trim', explode(',', strtolower((string) @ini_get('disable_functions')))) : array();
	}
	return function_exists($fn) && !in_array(strtolower($fn), $off, true);
}

function opm_ini($key)
{
	return opm_can('ini_get') ? (string) @ini_get($key) : '';
}

function opm_ini_set($key, $value)
{
	if (opm_can('ini_set')) {
		@ini_set($key, $value);
	}
}

function opm_bytes($v)
{
	$v = trim((string) $v);
	if ($v === '' || $v === '-1') {
		return -1;
	}
	$n = (float) $v;
	switch (strtolower(substr($v, -1))) {
		case 'g':
			$n *= 1024;
		case 'm':
			$n *= 1024;
		case 'k':
			$n *= 1024;
	}
	return (int) $n;
}

// works out how long and how big this request may get on this host, the panel can only ask for less
function opm_limits($p)
{
	if (opm_can('set_time_limit')) {
		@set_time_limit(120);
	}
	$tl = (int) opm_ini('max_execution_time');
	$budget = isset($p['budget']) ? max(1, min(20, (int) $p['budget'])) : 8;
	if ($tl > 0) {
		$budget = min($budget, max(1, (int) floor($tl * 0.4)));
	}
	$mem = opm_bytes(opm_ini('memory_limit'));
	if ($mem > 0 && $mem < 268435456) {
		opm_ini_set('memory_limit', '256M');
		$mem = opm_bytes(opm_ini('memory_limit'));
	}
	$cap = isset($p['max']) ? max(32768, min(8388608, (int) $p['max'])) : 4194304;
	if ($mem > 0) {
		$cap = max(32768, min($cap, (int) (($mem - memory_get_usage()) / 6)));
	}
	$GLOBALS['opm'] = array('deadline' => microtime(true) + $budget, 'cap' => $cap, 'time_limit' => $tl, 'memory' => $mem, 'sent' => false);
}

function opm_late()
{
	return microtime(true) > $GLOBALS['opm']['deadline'];
}

// a fatal error still gets an answer the panel can read, so it knows to ask for less
function opm_fatal()
{
	$e = error_get_last();
	if (!empty($GLOBALS['opm']['sent']) || !$e || !in_array($e['type'], array(E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE), true)) {
		return;
	}
	$kind = 'error';
	if (stripos($e['message'], 'Allowed memory size') !== false || stripos($e['message'], 'Out of memory') !== false) {
		$kind = 'memory';
	} elseif (stripos($e['message'], 'Maximum execution time') !== false) {
		$kind = 'time';
	}
	opm_json(500, array('error' => substr($e['message'], 0, 300), 'fatal' => $kind));
}

// when something on the site already printed output, headers are gone and the answer is marked inside the body instead
function opm_out($code, $type, $body, $gz)
{
	$GLOBALS['opm']['sent'] = true;
	$sum = md5($body);
	if ($gz) {
		$body = gzencode($body, 3);
	}
	if (headers_sent()) {
		echo "\nOPM-INLINE " . json_encode(array('code' => $code, 'gz' => $gz ? 1 : 0, 'md5' => $sum, 'len' => strlen($body))) . "\n" . $body;
		exit;
	}
	http_response_code($code);
	header('Content-Type: ' . $type);
	header('X-OPM: 1');
	header('X-OPM-MD5: ' . $sum);
	header('Cache-Control: no-store');
	if ($gz) {
		header('X-OPM-Gzip: 1');
	}
	header('Content-Length: ' . strlen($body));
	echo $body;
	exit;
}

function opm_json($code, $data)
{
	$body = json_encode($data);
	if ($body === false) {
		// one string that isn't valid UTF-8 would sink the whole answer, send the rest without it
		$body = json_encode($data, JSON_PARTIAL_OUTPUT_ON_ERROR);
	}
	opm_out($code, 'application/json', (string) $body, false);
}

function opm_send($body, $gz)
{
	opm_out(200, 'application/octet-stream', $body, $gz);
}

// the folder the site lives in: usually ABSPATH, one up when WordPress has its own folder or wp-content sits next to a linked core
function opm_root()
{
	static $root = null;
	if ($root !== null) {
		return $root;
	}
	$abs = rtrim(opm_slash(ABSPATH), '/');
	$root = $abs;
	$hp = trim((string) parse_url((string) get_option('home'), PHP_URL_PATH), '/');
	$sp = trim((string) parse_url((string) get_option('siteurl'), PHP_URL_PATH), '/');
	if ($sp !== $hp && ($hp === '' || strpos($sp . '/', $hp . '/') === 0)) {
		$sub = trim(substr($sp, strlen($hp)), '/');
		if ($sub !== '' && substr($abs, -strlen($sub) - 1) === '/' . $sub) {
			$root = substr($abs, 0, -strlen($sub) - 1);
		}
	}
	$content = defined('WP_CONTENT_DIR') ? rtrim(opm_slash(WP_CONTENT_DIR), '/') : '';
	for ($up = 0; $up < 2 && $content !== '' && strpos($content . '/', $root . '/') !== 0 && strlen(dirname($root)) > 1; $up++) {
		$root = dirname($root);
	}
	if ($content !== '' && strpos($content . '/', $root . '/') !== 0) {
		$root = $abs;
	}
	return $root;
}

// the core's folder below the root, '' when they are the same
function opm_core_rel()
{
	$abs = rtrim(opm_slash(ABSPATH), '/');
	return $abs === opm_root() ? '' : (string) substr($abs, strlen(opm_root()) + 1);
}

// core files linked in from a shared copy (Pressable, WordPress.com) aren't the site's own, the new host gets a fresh core
function opm_core_linked()
{
	$abs = rtrim(ABSPATH, '/\\');
	return is_link($abs) || is_link(ABSPATH . 'wp-settings.php') || is_link(ABSPATH . 'wp-includes');
}

// Windows hands paths back with backslashes; everywhere else a backslash is an ordinary character in a name
function opm_slash($path)
{
	return DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', (string) $path) : (string) $path;
}

// a name that isn't valid UTF-8 can't travel in JSON, it goes as // plus base64 (no real relative path starts with //)
function opm_wire($path)
{
	return $path === '' || @preg_match('//u', $path) === 1 ? $path : '//' . base64_encode($path);
}

function opm_unwire($name)
{
	$name = (string) $name;
	if (strncmp($name, '//', 2) !== 0) {
		return $name;
	}
	$raw = base64_decode(substr($name, 2), true);
	return $raw === false ? '' : $raw;
}

// wp-config.php may sit one folder above the install, the way WordPress itself finds it
function opm_config_path()
{
	if (@file_exists(ABSPATH . 'wp-config.php')) {
		return ABSPATH . 'wp-config.php';
	}
	$up = dirname(ABSPATH) . '/wp-config.php';
	if (@file_exists($up) && !@file_exists(dirname(ABSPATH) . '/wp-settings.php')) {
		return $up;
	}
	return '';
}

function opm_platform()
{
	if ((defined('IS_ATOMIC') && IS_ATOMIC) || defined('WPCOMSH_VERSION') || defined('IS_WPCOM')) {
		return 'wpcom';
	}
	if (defined('IS_PRESSABLE') && IS_PRESSABLE) {
		return 'pressable';
	}
	return '';
}

// Jetpack linked to WordPress.com, which a second copy of the site confuses
function opm_jetpack()
{
	if (!class_exists('Jetpack')) {
		return false;
	}
	if (method_exists('Jetpack', 'is_connection_ready')) {
		return (bool) Jetpack::is_connection_ready();
	}
	return method_exists('Jetpack', 'is_active') ? (bool) Jetpack::is_active() : false;
}

// the sites of a network, and the details of one of them when the panel names it
function opm_network($blog)
{
	global $wpdb;
	if (!is_multisite()) {
		return array();
	}
	$sites = array();
	foreach ((array) $wpdb->get_results('SELECT blog_id, domain, path, archived, deleted FROM ' . $wpdb->blogs . ' ORDER BY blog_id LIMIT 500', ARRAY_A) as $b) {
		$sites[] = array((int) $b['blog_id'], $b['domain'] . $b['path'], (int) $b['archived'] || (int) $b['deleted']);
	}
	$out = array('sites' => $sites, 'subdomains' => is_subdomain_install(), 'main' => function_exists('get_main_site_id') ? (int) get_main_site_id() : 1);
	$admins = get_site_option('site_admins');
	$out['super_admins'] = is_array($admins) ? array_values($admins) : array();
	$net = get_site_option('active_sitewide_plugins');
	$out['network_plugins'] = is_array($net) ? array_keys($net) : array();
	if ($blog > 0 && get_blog_details($blog)) {
		switch_to_blog($blog);
		$up = wp_upload_dir(null, false);
		$plugins = get_option('active_plugins');
		$out['blog'] = array(
			'id' => $blog,
			'home' => get_option('home'),
			'siteurl' => get_option('siteurl'),
			'prefix' => $wpdb->get_blog_prefix($blog),
			'admin_email' => (string) get_option('admin_email'),
			'upload_rel' => opm_rel(isset($up['basedir']) ? $up['basedir'] : ''),
			'upload_url' => isset($up['baseurl']) ? $up['baseurl'] : '',
			'plugins' => is_array($plugins) ? array_values($plugins) : array(),
		);
		restore_current_blog();
	}
	return $out;
}

function opm_info($p = array())
{
	global $wpdb, $wp_version;
	$admin = get_option('admin_email');
	$off = array();
	foreach (array('set_time_limit', 'scandir', 'opendir', 'file_get_contents', 'fopen', 'gzencode', 'ini_set') as $fn) {
		if (!opm_can($fn)) {
			$off[] = $fn;
		}
	}
	$dbBytes = 0;
	foreach ((array) $wpdb->get_results('SHOW TABLE STATUS', ARRAY_A) as $s) {
		if (strpos($s['Name'], $wpdb->base_prefix) === 0) {
			$dbBytes += (int) $s['Data_length'] + (int) $s['Index_length'];
		}
	}
	$cfg = opm_config_path();
	$plugins = get_option('active_plugins');
	return array(
		'agent' => 3,
		'wp' => $wp_version,
		'php' => PHP_VERSION,
		'home' => get_option('home'),
		'siteurl' => get_option('siteurl'),
		'abspath' => opm_slash(ABSPATH),
		'root' => opm_root() . '/',
		'core' => opm_core_rel(),
		'core_linked' => opm_core_linked(),
		'config_rel' => $cfg !== '' ? opm_rel($cfg) : 'wp-config.php',
		'platform' => opm_platform(),
		'jetpack' => opm_jetpack(),
		'network' => opm_network(isset($p['blog']) ? (int) $p['blog'] : 0),
		'content_dir' => defined('WP_CONTENT_DIR') ? opm_slash(WP_CONTENT_DIR) : '',
		'prefix' => $wpdb->base_prefix,
		'charset' => $wpdb->charset ? $wpdb->charset : 'utf8mb4',
		'multisite' => is_multisite(),
		'mysqli' => ($wpdb->dbh instanceof mysqli),
		'db_server' => method_exists($wpdb, 'db_server_info') ? $wpdb->db_server_info() : $wpdb->db_version(),
		'db_bytes' => $dbBytes,
		'admin_email' => is_string($admin) ? $admin : '',
		'config' => $cfg !== '' && @is_readable($cfg) ? 'file' : 'built',
		'gzip' => opm_can('gzencode'),
		'plugin_dir' => opm_rel(dirname(__FILE__)),
		'plugins' => is_array($plugins) ? array_values($plugins) : array(),
		'limits' => array(
			'time' => $GLOBALS['opm']['time_limit'],
			'memory' => $GLOBALS['opm']['memory'],
			'cap' => $GLOBALS['opm']['cap'],
			'post' => opm_bytes(opm_ini('post_max_size')),
			'disabled' => $off,
			'basedir' => opm_ini('open_basedir'),
			'server' => isset($_SERVER['SERVER_SOFTWARE']) ? (string) $_SERVER['SERVER_SOFTWARE'] : '',
			'inline' => headers_sent(),
		),
		'seen_ip' => isset($_SERVER['HTTP_CF_CONNECTING_IP']) ? (string) $_SERVER['HTTP_CF_CONNECTING_IP'] : (isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : ''),
	);
}

function opm_rel($full)
{
	$full = opm_slash($full);
	$root = opm_root() . '/';
	return strpos($full, $root) === 0 ? substr($full, strlen($root)) : '';
}

// these never need to move: caches, update scratch space, backup plugin archives and this plugin
function opm_excluded($rel)
{
	static $skip = null;
	if ($skip === null) {
		$content = opm_rel(defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH . 'wp-content');
		if ($content === '') {
			$content = 'wp-content';
		}
		$cfg = opm_config_path();
		$skip = array('wp-config.php' => true, opm_rel(dirname(__FILE__)) => true);
		if ($cfg !== '' && opm_rel($cfg) !== '') {
			$skip[opm_rel($cfg)] = true;
		}
		foreach (array('cache', 'upgrade', 'upgrade-temp-backup', 'ai1wm-backups', 'updraft', 'backups-dup-lite', 'backups-dup-pro', 'wpvividbackups', 'backup-db', 'backuply', 'et-cache', 'backupwordpress', 'backwpup', 'wp-clone', 'snapshots') as $d) {
			$skip[$content . '/' . $d] = true;
		}
	}
	return isset($skip[$rel]);
}

// a link that is part of WordPress itself, the new host installs the same version instead
function opm_core_item($path)
{
	$core = opm_core_rel();
	if ($core !== '' && ($path === $core || strpos($path, $core . '/') === 0)) {
		return true;
	}
	$named = strpos($path, '/') === false && preg_match('/^(wp-admin|wp-includes|wp-[a-z-]+\.php|index\.php|xmlrpc\.php|license\.txt|readme\.html)$/', $path);
	if ($core === '' || !$named) {
		return (bool) $named;
	}
	// WordPress.com and Pressable link wp-admin and the wp-*.php files at the top into the shared core
	$real = @realpath(opm_root() . '/' . $path);
	$abs = @realpath(ABSPATH);
	return $real !== false && $abs !== false && strpos(opm_slash($real), rtrim(opm_slash($abs), '/') . '/') === 0;
}

// scandir, or opendir where the host turned scandir off
function opm_scandir($dir)
{
	if (opm_can('scandir')) {
		$n = @scandir($dir);
		if ($n !== false) {
			return $n;
		}
	}
	if (opm_can('opendir') && ($h = @opendir($dir))) {
		$n = array();
		while (($e = readdir($h)) !== false) {
			$n[] = $e;
		}
		closedir($h);
		return $n;
	}
	return false;
}

function opm_read($full)
{
	if (opm_can('file_get_contents')) {
		return @file_get_contents($full);
	}
	if (opm_can('fopen') && ($fh = @fopen($full, 'rb'))) {
		$data = '';
		while (!feof($fh)) {
			$data .= (string) fread($fh, 1048576);
		}
		fclose($fh);
		return $data;
	}
	return false;
}

// one page of the tree in sorted depth-first order, resuming after cursor (the last path of the previous page)
function opm_list($cursor, $limit)
{
	$out = array();
	$cursor = opm_unwire($cursor);
	$parts = $cursor === '' ? null : explode('/', $cursor);
	$done = opm_walk(opm_root(), '', $parts, $out, $limit);
	return array('entries' => $out, 'done' => $done);
}

function opm_walk($dir, $rel, $cursor, &$out, $limit)
{
	$names = opm_scandir($dir);
	if ($names === false) {
		$out[] = array(opm_wire($rel), 'e', 0);
		return true;
	}
	sort($names, SORT_STRING);
	foreach ($names as $name) {
		if ($name === '.' || $name === '..') {
			continue;
		}
		$path = $rel === '' ? $name : $rel . '/' . $name;
		$full = $dir . '/' . $name;
		if ($cursor !== null) {
			$c = strcmp($name, $cursor[0]);
			if ($c < 0) {
				continue;
			}
			if ($c === 0) {
				// already sent; descend only when its children are not all sent yet
				$rest = array_slice($cursor, 1);
				$cursor = null;
				if (is_dir($full) && !is_link($full)) {
					if (!opm_walk($full, $path, $rest ? $rest : null, $out, $limit)) {
						return false;
					}
				}
				continue;
			}
			$cursor = null;
		}
		if (count($out) >= $limit || (count($out) > 0 && opm_late())) {
			return false;
		}
		if (opm_excluded($path)) {
			continue;
		}
		if (is_link($full)) {
			$out[] = array(opm_wire($path), opm_core_item($path) ? 'k' : 'l', 0);
			continue;
		}
		if (is_dir($full)) {
			// another WordPress inside this one (an addon domain on cPanel) is not part of this site
			if ($path !== opm_core_rel() && (file_exists($full . '/wp-settings.php') || file_exists($full . '/wp-config.php'))) {
				$out[] = array(opm_wire($path), 'x', 0);
				continue;
			}
			$out[] = array(opm_wire($path), 'd', 0);
			if (!opm_walk($full, $path, null, $out, $limit)) {
				return false;
			}
			continue;
		}
		if (is_file($full)) {
			$out[] = array(opm_wire($path), is_readable($full) ? 'f' : 'u', (int) @filesize($full), (int) @filemtime($full));
		}
	}
	return true;
}

// resolves a path the panel asked for, only regular files inside the install
function opm_path($rel)
{
	if ($rel === '' || $rel[0] === '/' || strpos($rel, "\0") !== false) {
		return false;
	}
	foreach (explode('/', $rel) as $seg) {
		if ($seg === '..' || $seg === '.' || $seg === '') {
			return false;
		}
	}
	$full = opm_root() . '/' . $rel;
	$real = realpath($full);
	$base = realpath(opm_root());
	if ($real === false || $base === false || strpos(opm_slash($real), rtrim(opm_slash($base), '/') . '/') !== 0 || is_link($full) || !is_file($full)) {
		return false;
	}
	return $full;
}

// sends as many of the asked files as fit the size and time this request has; the panel asks again for the rest
function opm_files($paths)
{
	$body = '';
	foreach ($paths as $rel) {
		$rel = (string) $rel;
		$full = opm_path(opm_unwire($rel));
		if ($full !== false && $body !== '' && strlen($body) + (int) @filesize($full) > $GLOBALS['opm']['cap']) {
			break;
		}
		$data = $full === false ? false : opm_read($full);
		if ($data === false) {
			$body .= 'M ' . base64_encode($rel) . "\n";
		} else {
			$body .= 'F ' . strlen($data) . ' ' . base64_encode($rel) . "\n" . $data;
		}
		if (opm_late()) {
			break;
		}
	}
	return $body . "END\n";
}

// a piece of a big file, streamed so it never sits in memory
function opm_chunk($rel, $offset, $len)
{
	$full = opm_path(opm_unwire($rel));
	$fh = $full === false || !opm_can('fopen') ? false : @fopen($full, 'rb');
	if ($fh === false) {
		opm_send("M\nEND\n", false);
	}
	clearstatcache();
	$size = (int) filesize($full);
	$offset = max(0, $offset);
	$n = max(0, min(max(65536, min(8388608, $len)), $size - $offset));
	$head = 'C ' . $n . ' ' . $size . "\n";
	$GLOBALS['opm']['sent'] = true;
	if (!headers_sent()) {
		http_response_code(200);
		header('Content-Type: application/octet-stream');
		header('X-OPM: 1');
		header('Cache-Control: no-store');
		header('Content-Length: ' . (strlen($head) + $n + 39));
	} else {
		echo "\nOPM-INLINE " . json_encode(array('code' => 200, 'gz' => 0, 'md5' => '', 'len' => strlen($head) + $n + 39)) . "\n";
	}
	echo $head;
	fseek($fh, $offset);
	$ctx = hash_init('md5');
	$left = $n;
	while ($left > 0) {
		$data = (string) fread($fh, min(65536, $left));
		if ($data === '') {
			break;
		}
		hash_update($ctx, $data);
		echo $data;
		$left -= strlen($data);
	}
	fclose($fh);
	echo 'H ' . hash_final($ctx) . "\nEND\n";
	exit;
}

// wp-config.php as a file, or rebuilt from the running site when the host won't let PHP read it
function opm_config($built = false)
{
	$path = opm_config_path();
	$data = $path === '' || $built ? false : opm_read($path);
	if ($data === false) {
		$data = opm_config_built();
	}
	return 'F ' . strlen($data) . ' ' . base64_encode('wp-config.php') . "\n" . $data . "END\n";
}

function opm_config_built()
{
	global $wpdb;
	$out = "<?php\n// rebuilt by OpenPanel Migrate, the old host did not allow reading the original file\n";
	foreach (array('DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST', 'DB_CHARSET', 'DB_COLLATE', 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT') as $c) {
		if (defined($c)) {
			$out .= 'define(' . var_export($c, true) . ', ' . var_export(constant($c), true) . ");\n";
		}
	}
	$out .= '$table_prefix = ' . var_export($wpdb->base_prefix, true) . ";\n";
	$core = opm_core_rel();
	$out .= "define('WP_DEBUG', false);\n\nif (!defined('ABSPATH')) {\n\tdefine('ABSPATH', __DIR__ . '/" . ($core !== '' ? addslashes($core) . '/' : '') . "');\n}\nrequire_once ABSPATH . 'wp-settings.php';\n";
	return $out;
}

function opm_table_list()
{
	global $wpdb;
	$rows = $wpdb->get_results('SHOW FULL TABLES', ARRAY_N);
	$out = array();
	foreach ((array) $rows as $r) {
		$out[$r[0]] = $r[1];
	}
	return $out;
}

function opm_tables()
{
	global $wpdb;
	$status = array();
	foreach ((array) $wpdb->get_results('SHOW TABLE STATUS', ARRAY_A) as $s) {
		$status[$s['Name']] = $s;
	}
	$tables = array();
	$other = 0;
	foreach (opm_table_list() as $name => $type) {
		if (strpos($name, $wpdb->base_prefix) !== 0) {
			$other++;
			continue;
		}
		$s = isset($status[$name]) ? $status[$name] : array();
		$tables[] = array(
			'name' => $name,
			'view' => $type !== 'BASE TABLE',
			'rows' => isset($s['Rows']) ? (int) $s['Rows'] : 0,
			'bytes' => isset($s['Data_length']) ? (int) $s['Data_length'] : 0,
		);
	}
	return array('tables' => $tables, 'other' => $other);
}

function opm_check_table($table)
{
	global $wpdb;
	$list = opm_table_list();
	if ($table === '' || !isset($list[$table]) || strpos($table, $wpdb->base_prefix) !== 0) {
		opm_json(404, array('error' => 'no such table'));
	}
	return '`' . str_replace('`', '``', $table) . '`';
}

function opm_schema($table)
{
	global $wpdb;
	$q = opm_check_table($table);
	$row = $wpdb->get_row('SHOW CREATE TABLE ' . $q, ARRAY_N);
	if (!$row) {
		opm_json(500, array('error' => 'SHOW CREATE TABLE failed: ' . $wpdb->last_error));
	}
	return array('sql' => $row[1]);
}

function opm_count($table)
{
	global $wpdb;
	$q = opm_check_table($table);
	return array('rows' => (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $q), 'stamp' => opm_stamp($table));
}

// a fingerprint per table, so a later sync only copies what changed; big tables get a cheaper one
function opm_sums($names)
{
	global $wpdb;
	$status = array();
	foreach ((array) $wpdb->get_results('SHOW TABLE STATUS', ARRAY_A) as $s) {
		$status[$s['Name']] = $s;
	}
	$out = array();
	foreach ($names as $t) {
		$t = (string) $t;
		if (!isset($status[$t]) || strpos($t, $wpdb->base_prefix) !== 0) {
			$out[$t] = null;
			continue;
		}
		$q = opm_quote_ident($t);
		$sum = '';
		$bytes = (int) $status[$t]['Data_length'];
		if ($bytes < 67108864) {
			$row = $wpdb->get_row('CHECKSUM TABLE ' . $q, ARRAY_N);
			$sum = $row && $row[1] !== null ? (string) $row[1] : '';
		}
		$max = '';
		list(, , $pk, $byKey) = opm_columns($q);
		if ($byKey && count($pk) === 1) {
			$max = (string) $wpdb->get_var('SELECT MAX(' . opm_quote_ident($pk[0]) . ') FROM ' . $q);
		}
		$out[$t] = array('rows' => (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $q), 'stamp' => opm_stamp($t), 'sum' => $sum, 'max' => $max, 'bytes' => $bytes);
		if (opm_late()) {
			break;
		}
	}
	return array('sums' => $out);
}

// when the table was last written to, as far as the server tells
function opm_stamp($table)
{
	global $wpdb;
	// MySQL 8 serves this from a day-old cache unless told otherwise
	$wpdb->suppress_errors(true);
	$wpdb->query('SET SESSION information_schema_stats_expiry = 0');
	$at = $wpdb->get_var($wpdb->prepare('SELECT UPDATE_TIME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table));
	$wpdb->suppress_errors(false);
	return (string) $at;
}

function opm_quote_ident($name)
{
	return '`' . str_replace('`', '``', $name) . '`';
}

// columns that can be written, and the integer primary key rows are paged by when there is one
function opm_columns($q)
{
	global $wpdb;
	$cols = array();
	$types = array();
	foreach ((array) $wpdb->get_results('SHOW COLUMNS FROM ' . $q, ARRAY_A) as $c) {
		// generated columns can't be written to
		if (stripos($c['Extra'], 'GENERATED') !== false) {
			continue;
		}
		$cols[] = $c['Field'];
		$types[$c['Field']] = strtolower($c['Type']);
	}
	$pk = array();
	foreach ((array) $wpdb->get_results('SHOW KEYS FROM ' . $q . " WHERE Key_name = 'PRIMARY'", ARRAY_A) as $k) {
		$pk[(int) $k['Seq_in_index']] = $k['Column_name'];
	}
	ksort($pk);
	$pk = array_values($pk);
	$byKey = count($pk) > 0;
	foreach ($pk as $k) {
		if (!isset($types[$k]) || !preg_match('/^(tiny|small|medium|big)?int/', $types[$k])) {
			$byKey = false;
		}
	}
	return array($cols, $types, $pk, $byKey);
}

// key values from the worker as clean numbers, null when they don't fit the key
function opm_key_values($pk, $key)
{
	$vals = array();
	foreach ((array) $key as $v) {
		$v = preg_replace('/[^0-9\-]/', '', (string) $v);
		$vals[] = $v === '' ? '0' : $v;
	}
	return count($vals) === count($pk) ? $vals : null;
}

// the rows that come after a key, written so the server can seek on the first column instead of reading from the start
function opm_after($pk, $vals)
{
	$n = count($pk);
	$expr = opm_quote_ident($pk[$n - 1]) . ' > ' . $vals[$n - 1];
	for ($i = $n - 2; $i >= 0; $i--) {
		$k = opm_quote_ident($pk[$i]);
		$expr = $k . ' > ' . $vals[$i] . ' OR (' . $k . ' = ' . $vals[$i] . ' AND ' . $expr . ')';
	}
	return $n === 1 ? ' WHERE ' . $expr : ' WHERE ' . opm_quote_ident($pk[0]) . ' >= ' . $vals[0] . ' AND (' . $expr . ')';
}

function opm_key_is($pk, $vals)
{
	$parts = array();
	foreach ($pk as $i => $k) {
		$parts[] = opm_quote_ident($k) . ' = ' . $vals[$i];
	}
	return ' WHERE ' . implode(' AND ', $parts);
}

function opm_literal($dbh, $f, $v)
{
	static $numeric = array(MYSQLI_TYPE_DECIMAL, MYSQLI_TYPE_NEWDECIMAL, MYSQLI_TYPE_TINY, MYSQLI_TYPE_SHORT, MYSQLI_TYPE_LONG, MYSQLI_TYPE_FLOAT, MYSQLI_TYPE_DOUBLE, MYSQLI_TYPE_LONGLONG, MYSQLI_TYPE_INT24, MYSQLI_TYPE_YEAR);
	static $binary = array(MYSQLI_TYPE_TINY_BLOB, MYSQLI_TYPE_MEDIUM_BLOB, MYSQLI_TYPE_LONG_BLOB, MYSQLI_TYPE_BLOB, MYSQLI_TYPE_STRING, MYSQLI_TYPE_VAR_STRING);
	if ($v === null) {
		return 'NULL';
	}
	if (in_array($f->type, $numeric, true) && is_numeric($v)) {
		return $v;
	}
	if ($f->type === MYSQLI_TYPE_BIT || $f->type === MYSQLI_TYPE_GEOMETRY || ($f->charsetnr === 63 && in_array($f->type, $binary, true))) {
		return $v === '' ? "''" : '0x' . bin2hex($v);
	}
	return "'" . mysqli_real_escape_string($dbh, $v) . "'";
}

// rows as REPLACE statements, so a batch that runs twice after a resume doesn't fail on duplicate keys
function opm_rows($table, $cursor, $p)
{
	global $wpdb;
	$q = opm_check_table($table);
	$dbh = $wpdb->dbh;
	if (!($dbh instanceof mysqli)) {
		opm_json(500, array('error' => 'this site does not use mysqli'));
	}
	list($cols, $types, $pk, $byKey) = opm_columns($q);
	if (!is_array($cursor)) {
		$cursor = $byKey ? array('key' => null) : array('offset' => 0, 'stamp' => opm_stamp($table));
	}
	// a copy that began by position carries on by position
	$byKey = $byKey && array_key_exists('key', $cursor);
	$cap = $GLOBALS['opm']['cap'];
	$per = isset($p['rows']) ? max(1, min(1000, (int) $p['rows'])) : 1000;
	// wide rows: read fewer at a time so one select can't outgrow the cap
	$st = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', str_replace(array('\\', '_', '%'), array('\\\\', '\\_', '\\%'), $table)), ARRAY_A);
	$avg = $st && !empty($st['Avg_row_length']) ? (int) $st['Avg_row_length'] : 0;
	if ($avg > 0) {
		$per = max(1, min($per, (int) ($cap / $avg)));
	}
	// a cell too big for one answer is left empty here and fetched in pieces afterwards
	$cellmax = $byKey && isset($p['cellmax']) ? max(16384, (int) $p['cellmax']) : 0;
	$exprs = array();
	$bigCols = array();
	foreach ($cols as $c) {
		$qi = opm_quote_ident($c);
		if ($cellmax && preg_match('/^(medium|long)(text|blob)/', $types[$c])) {
			$exprs[] = 'IF(OCTET_LENGTH(' . $qi . ') > ' . $cellmax . ", '', " . $qi . ') AS ' . $qi;
			$bigCols[] = $c;
		} elseif (strpos($types[$c], 'bit') === 0) {
			// the driver hands BIT back as digits or as raw bytes depending on its build, a number is the same everywhere
			$exprs[] = '(' . $qi . ' + 0) AS ' . $qi;
		} else {
			$exprs[] = $qi;
		}
	}
	$nCols = count($cols);
	foreach ($bigCols as $c) {
		$qi = opm_quote_ident($c);
		$exprs[] = 'IF(OCTET_LENGTH(' . $qi . ') > ' . $cellmax . ', CHAR_LENGTH(' . $qi . '), 0)';
	}
	$select = implode(', ', $exprs);
	$head = 'REPLACE INTO ' . $q . ' (' . implode(', ', array_map('opm_quote_ident', $cols)) . ') VALUES ';
	$keyIdx = array();
	foreach ($byKey ? $pk : array() as $k) {
		$keyIdx[] = array_search($k, $cols, true);
	}
	$keyOrder = implode(', ', array_map('opm_quote_ident', $pk));
	$body = '';
	$done = false;
	$stop = false;
	$rowsOut = 0;
	$big = array();
	while (!$stop) {
		if ($byKey) {
			$after = $cursor['key'] === null ? null : opm_key_values($pk, $cursor['key']);
			if ($cursor['key'] !== null && $after === null) {
				opm_json(400, array('error' => 'the cursor does not fit the key of this table'));
			}
			$sql = 'SELECT ' . $select . ' FROM ' . $q . ($after === null ? '' : opm_after($pk, $after)) . ' ORDER BY ' . $keyOrder . ' LIMIT ' . $per;
		} else {
			$order = $pk ? ' ORDER BY ' . $keyOrder : '';
			$sql = 'SELECT ' . $select . ' FROM ' . $q . $order . ' LIMIT ' . (int) $cursor['offset'] . ', ' . $per;
		}
		$res = mysqli_query($dbh, $sql, MYSQLI_USE_RESULT);
		if (!$res) {
			opm_json(500, array('error' => 'select failed: ' . mysqli_error($dbh)));
		}
		$fields = mysqli_fetch_fields($res);
		$n = 0;
		$stmt = '';
		while ($row = mysqli_fetch_row($res)) {
			$vals = array();
			for ($i = 0; $i < $nCols; $i++) {
				$vals[] = opm_literal($dbh, $fields[$i], $row[$i]);
			}
			// one column: the bare value, the way cursors were always stored; more: the list
			$key = null;
			if ($byKey) {
				$key = array();
				foreach ($keyIdx as $ki) {
					$key[] = $row[$ki];
				}
				$key = count($key) === 1 ? $key[0] : $key;
			}
			foreach ($bigCols as $bi => $c) {
				if ((int) $row[$nCols + $bi] > 0) {
					$big[] = array($key, $c, (int) $row[$nCols + $bi]);
				}
			}
			$tuple = '(' . implode(',', $vals) . ')';
			if ($stmt !== '' && strlen($stmt) + strlen($tuple) > 1048576) {
				$body .= $head . $stmt . ";\n";
				$stmt = '';
			}
			$stmt .= ($stmt === '' ? '' : ',') . $tuple;
			$n++;
			if ($byKey) {
				$cursor['key'] = $key;
			}
			if (strlen($body) + strlen($stmt) >= $cap || opm_late()) {
				$stop = true;
				break;
			}
		}
		mysqli_free_result($res);
		if ($stmt !== '') {
			$body .= $head . $stmt . ";\n";
		}
		$rowsOut += $n;
		if (!$byKey) {
			$cursor['offset'] += $n;
		}
		if ($n < $per && !$stop) {
			$done = true;
			break;
		}
	}
	return $body . '-- OPM ' . json_encode(array('cursor' => $cursor, 'done' => $done, 'rows' => $rowsOut, 'big' => $big)) . "\nEND\n";
}

// one piece of an oversized cell, as an UPDATE that appends it to what is already there
function opm_cell($p)
{
	global $wpdb;
	$q = opm_check_table(isset($p['table']) ? (string) $p['table'] : '');
	$dbh = $wpdb->dbh;
	list($cols, , $pk, $byKey) = opm_columns($q);
	$col = isset($p['col']) ? (string) $p['col'] : '';
	if (!$byKey || !in_array($col, $cols, true)) {
		opm_json(400, array('error' => 'no such cell'));
	}
	$key = opm_key_values($pk, isset($p['key']) ? $p['key'] : '');
	if ($key === null) {
		opm_json(400, array('error' => 'no such cell'));
	}
	$off = isset($p['off']) ? max(0, (int) $p['off']) : 0;
	$len = isset($p['len']) ? max(1024, min(2097152, (int) $p['len'])) : 262144;
	$qc = opm_quote_ident($col);
	$where = opm_key_is($pk, $key);
	$res = mysqli_query($dbh, 'SELECT SUBSTRING(' . $qc . ', ' . ($off + 1) . ', ' . $len . '), CHAR_LENGTH(SUBSTRING(' . $qc . ', ' . ($off + 1) . ', ' . $len . ')) FROM ' . $q . $where);
	if (!$res) {
		opm_json(500, array('error' => 'select failed: ' . mysqli_error($dbh)));
	}
	$fields = mysqli_fetch_fields($res);
	$row = mysqli_fetch_row($res);
	mysqli_free_result($res);
	$body = '';
	$got = 0;
	if ($row && $row[0] !== null && $row[0] !== '') {
		$got = (int) $row[1];
		$body = 'UPDATE ' . $q . ' SET ' . $qc . ' = CONCAT(' . $qc . ', ' . opm_literal($dbh, $fields[0], $row[0]) . ')' . $where . ";\n";
	}
	return $body . '-- OPM ' . json_encode(array('got' => $got)) . "\nEND\n";
}

// keeps visitors out while the copy runs so nothing is ordered or posted in between; wp-admin stays open
function opm_maintenance($on, $minutes)
{
	if ($on) {
		update_option('opm_maintenance_until', time() + 60 * max(5, min(720, $minutes)), false);
	} else {
		delete_option('opm_maintenance_until');
	}
	return array('on' => $on);
}

function opm_maintenance_check()
{
	$until = (int) get_option('opm_maintenance_until');
	if ($until < time() || time() > OPM_EXPIRES || defined('WP_CLI') || defined('DOING_CRON') || PHP_SAPI === 'cli') {
		return;
	}
	$script = isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : '';
	if (preg_match('#/wp-(login|cron)\.php$#', $script)) {
		return;
	}
	if (is_admin()) {
		foreach (array_keys($_COOKIE) as $name) {
			if (strpos($name, 'wordpress_logged_in_') === 0) {
				return;
			}
		}
	}
	http_response_code(503);
	header('Retry-After: 600');
	header('Content-Type: text/html; charset=utf-8');
	header('Cache-Control: no-store');
	echo '<!doctype html><title>Maintenance</title><body style="font-family:sans-serif;text-align:center;padding:15% 1em"><h1>Back soon</h1><p>This site is being moved to a new server. Please try again in a little while.</p></body>';
	exit;
}

function opm_remove_self()
{
	$active = get_option('active_plugins');
	if (is_array($active)) {
		update_option('active_plugins', array_values(array_diff($active, array(OPM_BASENAME))));
	}
	opm_rmdir(dirname(__FILE__));
}

function opm_rmdir($dir)
{
	foreach ((array) opm_scandir($dir) as $name) {
		if ($name === '.' || $name === '..' || $name === '' || $name === false) {
			continue;
		}
		$full = $dir . '/' . $name;
		if (is_dir($full) && !is_link($full)) {
			opm_rmdir($full);
		} else {
			@unlink($full);
		}
	}
	@rmdir($dir);
}

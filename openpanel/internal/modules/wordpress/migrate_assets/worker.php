<?php
// Pulls a live WordPress site through the openpanel-migrate agent into this account; started by the panel with podman exec -d.
if (PHP_SAPI !== 'cli') {
	exit;
}
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
ini_set('display_errors', '0');
set_time_limit(0);
mysqli_report(MYSQLI_REPORT_OFF);

class OpmCancel extends Exception
{
}

// a stop the user can do something about; diag carries the likely reasons and the ways to go on
class OpmFail extends Exception
{
	public $diag;

	public function __construct($msg, $diag = null)
	{
		parent::__construct($msg);
		$this->diag = $diag;
	}
}

// the agent can't be installed or reached, the user has to install it by hand and continue
class OpmNeedsAgent extends OpmFail
{
}

// something in front of the old site refuses our requests
class OpmBlocked extends OpmFail
{
}

class OpmWorker
{
	const BASENAME = 'openpanel-migrate/openpanel-migrate.php';
	const MAXLEVEL = 6;

	private static $endpoints = array('/wp-admin/admin-ajax.php', '/index.php', '/wp-login.php', '/');
	private static $agents = array('Mozilla/5.0 (compatible; OpenPanel-Migrate/1.1)', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36');
	private static $labels = array(
		'retry' => 'Try again',
		'slow' => 'Try again, slower',
		'manual' => 'I\'ll install the plugin',
		'login' => 'Log in again',
		'insecure' => 'Ignore the certificate and continue',
		'auth' => 'Enter the site password',
		'skip' => 'Skip it and continue',
		'update' => 'Update WordPress here and continue',
		'subsite' => 'Move this site',
	);

	public $dir;
	public $job;
	public $s;
	private $ch;
	private $resolve = array();
	private $hdrs = array();
	private $errno = 0;
	private $lastLocation = '';
	private $lastSave = 0;
	private $db;
	// set while cleaning up after a cancel, so the cancel file doesn't abort the cleanup itself
	private $ignoreCancel = false;
	// one attempt only, for cleanup calls that must not hang around
	private $oneShot = false;
	// what is being copied right now, so a failure can offer to skip just that
	private $item = null;

	public function __construct($dir)
	{
		$this->dir = $dir;
		$this->job = json_decode((string) @file_get_contents($dir . '/job.json'), true);
		if (!is_array($this->job)) {
			throw new Exception('job.json is missing or broken');
		}
		$this->s = json_decode((string) @file_get_contents($dir . '/state.json'), true);
		if (!is_array($this->s)) {
			$this->s = array('started' => time());
		}
		$defaults = array(
			'status' => 'running', 'step' => 'connect', 'message' => '', 'error' => '', 'base' => '', 'agent_ok' => false, 'seen_agent' => false, 'info' => null,
			'ep' => 0, 'ua' => 0, 'waiting' => '', 'diag' => null, 'notes' => array(), 'maint' => 0, 'checked' => false,
			'pace' => array('level' => 0, 'min' => 0, 'pause' => 0, 'floor' => 0, 'clean' => 0, 'cap' => 4194304, 'fails' => array(), 'requests' => 0),
			'skip' => array('tables' => array(), 'files' => array()),
			'db' => array('tables' => null, 'i' => 0, 'created' => false, 'cursor' => null, 'rows' => 0, 'done' => false, 'views' => 0, 'other' => 0, 'pass' => 0, 'trows' => 0, 'changed' => array(), 'shadow' => false, 'sums' => array()),
			'files' => array('listed' => false, 'cursor' => '', 'msize' => 0, 'count' => 0, 'bytes' => 0, 'links' => 0, 'core_links' => 0, 'unreadable' => 0, 'nested' => array(), 'moff' => 0, 'done_count' => 0, 'done_bytes' => 0, 'part' => '', 'missing' => 0, 'done' => false, 'manifest' => 'manifest.ndjson', 'copy' => 'manifest.ndjson'),
			'finalized' => false,
			// a multisite network: which of its sites is moved and how its names map to a single site
			'ms' => null,
			// what finalize replaced, so a later sync can do the same to the tables it copies again
			'pairs' => array(),
			'hold' => '',
			'agent_kept' => false,
			'sync' => null,
			'imp' => null,
		);
		foreach ($defaults as $k => $v) {
			if (!array_key_exists($k, $this->s)) {
				$this->s[$k] = $v;
			} elseif (is_array($v) && is_array($this->s[$k])) {
				$this->s[$k] = array_merge($v, $this->s[$k]);
			}
		}
		foreach ((array) $this->job['pins'] as $host => $ip) {
			foreach ((array) $this->job['ports'] as $port) {
				$this->resolve[] = $host . ':' . (int) $port . ':' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip);
			}
		}
		$this->ch = curl_init();
		curl_setopt($this->ch, CURLOPT_COOKIEFILE, '');
	}

	public function log($msg)
	{
		@file_put_contents($this->dir . '/log.txt', '[' . gmdate('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND);
	}

	public function save()
	{
		$this->s['heartbeat'] = time();
		$this->lastSave = time();
		$tmp = $this->dir . '/state.json.tmp';
		$json = json_encode($this->s);
		if ($json === false) {
			// a stray string that isn't valid UTF-8 must not cost the job its state
			$json = json_encode($this->s, JSON_PARTIAL_OUTPUT_ON_ERROR);
		}
		file_put_contents($tmp, $json);
		rename($tmp, $this->dir . '/state.json');
	}

	private function beat()
	{
		if (time() - $this->lastSave >= 15) {
			$this->save();
		}
	}

	private function cancelled()
	{
		return !$this->ignoreCancel && file_exists($this->dir . '/cancel');
	}

	private function checkCancel()
	{
		if ($this->cancelled()) {
			throw new OpmCancel('cancelled');
		}
		$this->beat();
	}

	private function step($step, $msg)
	{
		$this->s['step'] = $step;
		$this->s['message'] = $msg;
		$this->log($msg);
		$this->save();
	}

	private function note($text)
	{
		if (!in_array($text, $this->s['notes'], true)) {
			$this->s['notes'][] = $text;
		}
	}

	// sleeps in one-second steps so a cancel is noticed; with a message the page shows why nothing is moving
	private function wait($sec, $msg = '')
	{
		if ($msg !== '') {
			$this->s['waiting'] = $msg;
			$this->log($msg);
			$this->save();
		}
		for ($t = 0; $t < $sec; $t++) {
			sleep(1);
			$this->checkCancel();
		}
		if ($msg !== '') {
			$this->s['waiting'] = '';
		}
	}

	// how long to keep waiting on a host that throttles or stops answering
	private function patience()
	{
		return isset($this->job['patience']) ? max(30, (int) $this->job['patience']) : 1800;
	}

	// ---- reasons and options shown when a run stops

	private function diag($code, $reasons, $options)
	{
		$opts = array();
		foreach ($options as $id) {
			if ($id === 'skip' && !$this->item) {
				continue;
			}
			$label = self::$labels[$id];
			if ($id === 'skip') {
				$label = $this->item['kind'] === 'table' ? 'Skip the rest of this table' : 'Skip this file';
			}
			$opts[] = array('id' => $id, 'label' => $label);
		}
		return array('code' => $code, 'reasons' => array_values(array_filter($reasons)), 'options' => $opts, 'item' => $this->item);
	}

	private function myAddress()
	{
		$ip = $this->s['info'] && !empty($this->s['info']['seen_ip']) ? $this->s['info']['seen_ip'] : '';
		return $ip !== '' ? 'this server\'s address ' . $ip : 'this server\'s address';
	}

	// names what answered instead of WordPress, from the usual fingerprints
	private static function sniff($code, $h, $body)
	{
		$server = strtolower(self::hdr($h, 'server'));
		$head = substr($body, 0, 20000);
		// Cloudflare's rate limit page (error 1015) looks like its block page but only means "slower"
		if (strpos($server, 'cloudflare') !== false && self::hdr($h, 'cf-mitigated') === '' && ($code === 429 || preg_match('#error code: 1015|You are being rate limited#i', $head))) {
			return array('ratelimit', 'Cloudflare in front of the old site limits how many requests one address may send (a rate limiting rule). Raise or switch off that rule for the move, or let %IP% skip it.');
		}
		if (self::hdr($h, 'cf-mitigated') !== '' || (strpos($server, 'cloudflare') !== false && preg_match('#Just a moment|challenge-platform|Attention Required|cf-error-details#i', $head))) {
			return array('cloudflare', 'Cloudflare is showing a browser check or blocking the request. Turn off "Under Attack" and Bot Fight Mode for the move, or add a rule that lets ' . '%IP%' . ' through.');
		}
		if (self::hdr($h, 'x-sucuri-id') !== '' || stripos($head, 'Sucuri Website Firewall') !== false) {
			return array('sucuri', 'The Sucuri firewall in front of the old site blocked the request. Add %IP% to its allow list.');
		}
		if (stripos($head, 'Wordfence') !== false) {
			return array('wordfence', 'Wordfence on the old site blocked the request. In Wordfence, add %IP% to "Allowlisted IP addresses", or switch the firewall to Learning Mode for the move.');
		}
		if (stripos($head, 'imunify') !== false) {
			return array('imunify', 'Imunify360 on the old host blocked the request. Ask the old host to allow %IP%.');
		}
		if (preg_match('#mod_security|modsecurity|Not Acceptable!#i', $head) || $code === 406) {
			return array('modsecurity', 'The old host\'s web firewall (ModSecurity) rejected the request. Ask the old host to allow %IP% or turn ModSecurity off for the site during the move.');
		}
		if ($code === 508 || stripos($head, 'Resource Limit Is Reached') !== false) {
			return array('lve', 'The old hosting plan ran out of CPU, memory or processes (CloudLinux resource limit).');
		}
		if (preg_match('#captcha|are you a human|verify you are human#i', $head)) {
			return array('captcha', 'The old site answers with a human check instead of WordPress. Turn it off for the move or allow %IP%.');
		}
		return array('', '');
	}

	// ---- HTTP, always to a pinned IP so the host can't be pointed somewhere else halfway through

	private function req($method, $url, $fields = null, $timeout = 120)
	{
		$parts = parse_url($url);
		if (!$parts || empty($parts['host']) || !isset($this->job['pins'][strtolower($parts['host'])]) || !in_array(strtolower($parts['scheme']), array('http', 'https'), true)) {
			throw new OpmFail('Refusing to connect to ' . $url . ', it is not the site being moved.', $this->diag('redirect', array('The old site sends its visitors to another address. Start the migration with the address the site really opens at.'), array()));
		}
		$self = $this;
		$this->hdrs = array();
		$this->errno = 0;
		$opts = array(
			CURLOPT_URL => $url,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT => $timeout,
			CURLOPT_CONNECTTIMEOUT => 20,
			CURLOPT_RESOLVE => $this->resolve,
			CURLOPT_SSL_VERIFYPEER => empty($this->job['insecure']),
			CURLOPT_SSL_VERIFYHOST => empty($this->job['insecure']) ? 2 : 0,
			CURLOPT_USERAGENT => self::$agents[$this->s['ua'] ? 1 : 0],
			CURLOPT_ENCODING => '',
			CURLOPT_HTTPHEADER => array('Expect:'),
			CURLOPT_HEADERFUNCTION => function ($ch, $line) use ($self) {
				$self->header($line);
				return strlen($line);
			},
			CURLOPT_NOPROGRESS => false,
			CURLOPT_PROGRESSFUNCTION => function () use ($self) {
				return $self->tick();
			},
		);
		if (defined('CURLOPT_PROTOCOLS')) {
			$opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
		}
		// the old site sits behind HTTP basic auth
		$authPass = !empty($this->job['auth_user']) ? @file_get_contents($this->dir . '/auth') : false;
		if ($authPass !== false) {
			$opts[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
			$opts[CURLOPT_USERPWD] = $this->job['auth_user'] . ':' . $authPass;
		}
		if ($method === 'POST') {
			$opts[CURLOPT_POST] = true;
			$opts[CURLOPT_POSTFIELDS] = $fields;
		} else {
			$opts[CURLOPT_HTTPGET] = true;
		}
		curl_setopt_array($this->ch, $opts);
		$body = curl_exec($this->ch);
		if ($body === false) {
			$err = curl_error($this->ch);
			$this->errno = curl_errno($this->ch);
			if ($this->cancelled()) {
				throw new OpmCancel('cancelled');
			}
			if (in_array($this->errno, array(35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91), true)) {
				throw new OpmFail('TLS error talking to the old site: ' . $err, $this->diag('tls', array(
					'The old site\'s SSL certificate is expired, self-signed or made for another name.',
					'Something in front of the old site answers on port 443 with its own certificate.',
				), array('insecure', 'retry')));
			}
			return array(0, array(), $err);
		}
		return array((int) curl_getinfo($this->ch, CURLINFO_HTTP_CODE), $this->hdrs, $body);
	}

	public function header($line)
	{
		if (stripos($line, 'HTTP/') === 0) {
			$this->hdrs = array();
			return;
		}
		$p = strpos($line, ':');
		if ($p !== false) {
			$this->hdrs[strtolower(trim(substr($line, 0, $p)))][] = trim(substr($line, $p + 1));
		}
	}

	public function tick()
	{
		if ($this->cancelled()) {
			return 1;
		}
		$this->beat();
		return 0;
	}

	private static function hdr($h, $name)
	{
		return isset($h[$name]) ? $h[$name][count($h[$name]) - 1] : '';
	}

	private static function absolute($base, $loc)
	{
		if (preg_match('#^https?://#i', $loc)) {
			return $loc;
		}
		$p = parse_url($base);
		$origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
		if (strpos($loc, '//') === 0) {
			return $p['scheme'] . ':' . $loc;
		}
		if (strpos($loc, '/') === 0) {
			return $origin . $loc;
		}
		$path = isset($p['path']) ? $p['path'] : '/';
		return $origin . substr($path, 0, strrpos($path, '/') + 1) . $loc;
	}

	private function get($url)
	{
		$this->lastLocation = '';
		for ($i = 0; $i < 6; $i++) {
			list($code, $h, $body) = $this->req('GET', $url);
			if ($code >= 300 && $code < 400 && self::hdr($h, 'location') !== '') {
				$url = self::absolute($url, self::hdr($h, 'location'));
				$this->lastLocation = $url;
				continue;
			}
			return array($code, $h, $body, $url);
		}
		throw new OpmFail('Too many redirects at ' . $url, $this->diag('redirect', array('The old site keeps redirecting, usually a broken http/https or www rule.'), array('retry')));
	}

	// stops with the right reason when a page that should be WordPress is something else
	private function refuseIfBlocked($code, $h, $body, $what)
	{
		if ($code === 401 && stripos(self::hdr($h, 'www-authenticate'), 'basic') !== false) {
			throw new OpmFail('The old site asks for a username and password before it shows anything.', $this->diag('auth', array(
				'The site or its wp-admin sits behind HTTP basic auth (a browser password box). Enter that username and password and the migrator sends them with every request.',
			), array('auth')));
		}
		list($who, $why) = self::sniff($code, $h, $body);
		if ($who !== '' && $who !== 'lve' && $who !== 'ratelimit' && ($code === 403 || $code === 406 || $code === 503 || $code === 429 || $who === 'cloudflare' || $who === 'captcha')) {
			throw new OpmBlocked($what . ' was blocked (HTTP ' . $code . ').', $this->diag('blocked', array(str_replace('%IP%', $this->myAddress(), $why)), $this->s['seen_agent'] ? array('retry', 'slow') : array('retry', 'manual')));
		}
	}

	// ---- pace: how big and how fast requests to the old host are

	private function sizes()
	{
		$l = (int) $this->s['pace']['level'];
		return array(
			'chunk' => max(131072, 8388608 >> $l),
			'batch' => max(65536, min((int) $this->s['pace']['cap'], 4194304 >> $l)),
			'rows' => max(1, (int) (1000 / pow(4, $l))),
			'budget' => max(2, 8 - 2 * $l),
		);
	}

	private function shrink($why)
	{
		$p = &$this->s['pace'];
		$l = (string) $p['level'];
		$p['fails'][$l] = (isset($p['fails'][$l]) ? (int) $p['fails'][$l] : 0) + 1;
		$p['clean'] = 0;
		if ($p['level'] >= self::MAXLEVEL) {
			return false;
		}
		$p['level']++;
		$sz = $this->sizes();
		$this->log('Smaller requests from now on (' . $why . '): ' . round($sz['batch'] / 1024) . ' KB batches, ' . round($sz['chunk'] / 1024) . ' KB file pieces, ' . $sz['rows'] . ' rows a read');
		return true;
	}

	private function clean()
	{
		$p = &$this->s['pace'];
		$p['requests']++;
		$p['clean']++;
		if ($p['pause'] > $p['floor']) {
			$p['pause'] = max((int) $p['floor'], (int) floor($p['pause'] / 2));
		}
		// a size that failed twice is never tried again
		if ($p['clean'] >= 20 && $p['level'] > $p['min']) {
			$up = (string) ($p['level'] - 1);
			if (!isset($p['fails'][$up]) || $p['fails'][$up] < 2) {
				$p['level']--;
				$this->log('The old host keeps up, trying bigger requests again');
			}
			$p['clean'] = 0;
		}
		if ($this->s['maint'] && time() - $this->s['maint'] > 1800) {
			$this->s['maint'] = time();
			$this->maintenance(true);
		}
	}

	private function slowDown()
	{
		$p = &$this->s['pace'];
		$p['min'] = max((int) $p['min'], 3);
		$p['level'] = max((int) $p['level'], 3);
		$p['floor'] = max((int) $p['floor'], 2);
		$p['pause'] = max((int) $p['pause'], 2);
		$this->log('Going slowly: small requests with a pause between them');
	}

	// starting sizes that fit what the old host says about itself
	private function fitPace($limits)
	{
		$p = &$this->s['pace'];
		if (!empty($limits['cap'])) {
			$p['cap'] = max(32768, (int) $limits['cap']);
		}
		$t = isset($limits['time']) ? (int) $limits['time'] : 0;
		if ($t > 0 && $t < 20) {
			$p['level'] = max((int) $p['level'], $t < 8 ? 3 : 1);
		}
		$m = isset($limits['memory']) ? (int) $limits['memory'] : -1;
		if ($m > 0 && $m < 67108864) {
			$p['level'] = max((int) $p['level'], $m < 33554432 ? 3 : 2);
		}
		$p['min'] = (int) $p['level'];
		if (!empty($limits['disabled'])) {
			$this->log('The old host has these PHP functions turned off: ' . implode(', ', $limits['disabled']));
		}
		$this->log('Old host limits: ' . ($t > 0 ? $t . ' s per request' : 'no time limit') . ', ' . ($m > 0 ? round($m / 1048576) . ' MB memory' : 'no memory limit'));
	}

	// ---- agent

	private function call($action, $p, $timeout)
	{
		if (function_exists('gzdecode')) {
			$p['gz'] = 1;
		}
		$fields = http_build_query(array('openpanel_migrate' => $action, 'token' => $this->job['token'], 'p' => base64_encode(json_encode($p))));
		$url = $this->s['base'] . self::$endpoints[(int) $this->s['ep']];
		list($code, $h, $body) = $this->req('POST', $url, $fields, $timeout);
		$r = array('ours' => self::hdr($h, 'x-opm') === '1', 'code' => $code, 'h' => $h, 'body' => $body, 'gz' => self::hdr($h, 'x-opm-gzip') === '1', 'md5' => self::hdr($h, 'x-opm-md5'), 'url' => $url);
		// something on the old site printed output before the plugin could send headers
		if (!$r['ours'] && $code !== 0 && ($at = strpos($body, "\nOPM-INLINE ")) !== false) {
			$nl = strpos($body, "\n", $at + 1);
			$meta = $nl === false ? null : json_decode(substr($body, $at + 12, $nl - $at - 12), true);
			if (is_array($meta)) {
				$r['ours'] = true;
				$r['code'] = (int) $meta['code'];
				$r['gz'] = !empty($meta['gz']);
				$r['md5'] = (string) $meta['md5'];
				$r['body'] = (string) substr($body, $nl + 1, (int) $meta['len']);
				if (strlen($r['body']) < (int) $meta['len']) {
					$r['md5'] = 'cut';
				}
			}
		}
		return $r;
	}

	// asks the plugin on the old site for something, adapting size and speed to what the host puts up with
	private function agent($action, $p = array(), $raw = false, $timeout = 0)
	{
		$soft = 0;
		$netWait = 0;
		$net = 0;
		$thrWait = 0;
		$thr = 0;
		$redirects = 0;
		$retried = false;
		$tried = array();
		$ep0 = (int) $this->s['ep'];
		$ua0 = (int) $this->s['ua'];
		while (true) {
			$this->checkCancel();
			if ($this->s['pace']['pause'] > 0 && !$this->oneShot) {
				$this->wait((int) $this->s['pace']['pause']);
			}
			$sz = $this->sizes();
			$pp = $p;
			if ($action === 'rows') {
				$pp += array('max' => $sz['batch'], 'budget' => $sz['budget'], 'rows' => $sz['rows'], 'cellmax' => max(16384, (int) $sz['batch']));
			} elseif ($action === 'files' || $action === 'cell') {
				$pp += array('max' => $sz['batch'], 'budget' => $sz['budget']);
			} elseif ($action === 'chunk') {
				$pp += array('len' => $sz['chunk']);
			} elseif ($action === 'list') {
				$pp += array('budget' => $sz['budget'], 'limit' => max(50, 5000 >> (int) $this->s['pace']['level']));
			}
			$t = $timeout ? $timeout : ($action === 'chunk' ? 90 + (int) ($sz['chunk'] / 65536) : 60 + 6 * $sz['budget']);
			$r = $this->call($action, $pp, $t);
			$code = $r['code'];
			$body = $r['body'];
			$why = '';
			// a failure that is certainly about size or time shrinks at once, anything else gets one retry as it is first
			$sure = false;

			if ($r['ours']) {
				if ($r['gz']) {
					$body = @gzdecode($body);
				}
				if ($body === false || $r['md5'] === 'cut' || ($r['md5'] !== '' && md5($body) !== $r['md5'])) {
					$why = 'the answer arrived damaged or cut off';
				} elseif ($code === 200) {
					if ($raw === 'frames') {
						try {
							$out = self::frames($body);
							$this->clean();
							return $out;
						} catch (Exception $e) {
							$why = 'the answer arrived damaged or cut off';
						}
					} elseif ($raw) {
						if (substr($body, -4) === "END\n") {
							$this->clean();
							return $body;
						}
						$why = 'the answer was cut off';
					} else {
						$data = json_decode($body, true);
						if (is_array($data)) {
							$this->clean();
							return $data;
						}
						$why = 'the answer was unreadable';
					}
				} else {
					$data = json_decode($body, true);
					$msg = is_array($data) && isset($data['error']) ? $data['error'] : 'HTTP ' . $code;
					if ($code === 403) {
						throw new OpmNeedsAgent('The OpenPanel Migrate plugin on the old site refused the key. Install the plugin from this migration again.', $this->diag('key', array(
							'The plugin on the old site is from another migration, or is older than 7 days and expired.',
						), array('manual', 'login')));
					}
					if (is_array($data) && !empty($data['fatal']) && $data['fatal'] !== 'error') {
						$why = $data['fatal'] === 'memory' ? 'PHP on the old host ran out of memory' : 'PHP on the old host ran out of time';
						$sure = true;
					} else {
						throw new OpmFail('The old site failed on ' . $action . ': ' . $msg, $this->diag('source', array(
							'The old site\'s database or disk returned an error. A crashed table or a full disk on the old host looks like this.',
						), array('retry', 'skip')));
					}
				}
			} elseif ($code === 0) {
				// a timeout or a cut connection first gets smaller requests, a host that is gone gets patience
				$sizeable = in_array($this->errno, array(18, 28, 52, 56, 92), true);
				if (!$sizeable || $this->s['pace']['level'] >= self::MAXLEVEL) {
					if ($this->oneShot) {
						throw new Exception($body);
					}
					$ladder = array(5, 15, 30, 60, 120, 300);
					$w = $ladder[min($net, count($ladder) - 1)];
					$net++;
					if ($netWait >= $this->patience()) {
						$n = (int) $this->s['pace']['requests'];
						throw new OpmFail('The old site stopped answering: ' . $body, $this->diag($n > 0 ? 'stopped' : 'unreachable', $n > 0 ? array(
							'The old host answered ' . $n . ' requests and then went quiet. Hosts often ban an address that sends many requests in a row (fail2ban, mod_evasive, Imunify360, CSF). Ask the old host to allow ' . $this->myAddress() . ', then try again slower.',
							'The old host is down or restarting.',
						) : array(
							'The address is wrong, or the site is down.',
							'A firewall on the old host blocks ' . $this->myAddress() . '.',
							'The domain\'s DNS no longer points at the old host.',
						), array('retry', 'slow')));
					}
					$this->wait($w, 'The old site is not answering (' . $body . '), trying again in ' . $w . ' s');
					$netWait += $w;
					continue;
				}
				$why = $this->errno === 28 ? 'the request timed out' : 'the connection was cut';
				$sure = $this->errno === 28;
			} elseif ($code === 401 && stripos(self::hdr($r['h'], 'www-authenticate'), 'basic') !== false) {
				$this->refuseIfBlocked($code, $r['h'], $body, 'The request');
			} elseif ($code >= 300 && $code < 400 && self::hdr($r['h'], 'location') !== '' && $redirects++ < 3) {
				// http to https or www: follow it when it stays on the site being moved
				$loc = preg_replace('/[?#].*$/', '', self::absolute($r['url'], self::hdr($r['h'], 'location')));
				$ep = self::$endpoints[(int) $this->s['ep']];
				$host = strtolower((string) parse_url($loc, PHP_URL_HOST));
				if (isset($this->job['pins'][$host]) && substr($loc, -strlen($ep)) === $ep && rtrim(substr($loc, 0, -strlen($ep)), '/') !== $this->s['base']) {
					$this->s['base'] = rtrim(substr($loc, 0, -strlen($ep)), '/');
					$this->log('The old site redirects, using ' . $this->s['base']);
					continue;
				}
				$why = '';
				$code = 404;
			}

			if ($why === '' && in_array($code, array(429, 503, 508, 509), true)) {
				list($who, $text) = self::sniff($code, $r['h'], $body);
				if ($who === '' || $who === 'lve' || $who === 'ratelimit') {
					if ($this->oneShot) {
						throw new Exception('HTTP ' . $code);
					}
					$ra = (int) self::hdr($r['h'], 'retry-after');
					$ladder = array(5, 15, 30, 60, 120, 300);
					// WordPress answers 503 with a ten-minute Retry-After while it updates itself, which really takes seconds
					$busy = stripos($body, 'scheduled maintenance') !== false;
					$w = $busy ? 10 : ($ra > 0 ? min(120, $ra) : $ladder[min($thr, count($ladder) - 1)]);
					$thr++;
					$pace = &$this->s['pace'];
					$pace['pause'] = min(30, max(1, (int) $pace['pause'] * 2));
					$pace['clean'] = 0;
					if ($thr % 3 === 0) {
						$this->shrink('the old host is limiting requests');
					}
					if ($thrWait >= $this->patience()) {
						throw new OpmFail('The old host kept refusing requests (HTTP ' . $code . ') for ' . max(1, round($thrWait / 60)) . ' minutes.', $this->diag('throttled', $busy ? array(
							'The old site is stuck in WordPress maintenance mode. An update that broke off leaves a .maintenance file in the site\'s folder, delete it on the old host.',
						) : array(
							$who !== '' ? str_replace('%IP%', $this->myAddress(), $text) : 'The old hosting plan limits how many requests or how much CPU a site may use, and the copy keeps hitting that limit.',
							'The old site is busy with its own visitors right now. A quieter time of day may work.',
						), array('slow', 'retry')));
					}
					$this->wait($w, $busy ? 'The old site is in maintenance mode (WordPress is updating itself), waiting ' . $w . ' s' : ($who === 'ratelimit' ? 'Cloudflare is limiting requests' : 'The old host is limiting requests') . ' (HTTP ' . $code . '), waiting ' . $w . ' s');
					$thrWait += $w;
					continue;
				}
			}
			if ($why === '' && in_array($code, array(500, 502, 504, 520, 521, 522, 523, 524), true)) {
				$why = 'the old host answered HTTP ' . $code;
				$sure = $code === 504 || $code === 524;
			}

			if ($why !== '') {
				if ($this->oneShot) {
					throw new Exception($why);
				}
				if (!$sure && !$retried) {
					$retried = true;
					$this->wait(2);
					continue;
				}
				$retried = false;
				$soft++;
				if (!$this->shrink($why) && $soft >= 3) {
					$sz = $this->sizes();
					throw new OpmFail('Even the smallest request to the old site fails: ' . $why . '.', $this->diag('limit', array(
						'PHP on the old host has very little memory or time per request, or the host kills PHP processes early.',
						$this->item && $this->item['kind'] === 'table' ? 'One row of ' . $this->item['name'] . ' may be too big for the old host to read at all. Skipping keeps the rows copied so far.' : '',
						'A proxy or firewall in front of the old site cuts the answers off.',
					), array('retry', 'skip')));
				}
				$this->wait(min(30, 2 * $soft), '');
				continue;
			}

			// not an answer from the plugin: try the other ways in before deciding what it is
			$tried[$this->s['ep'] . '/' . $this->s['ua']] = true;
			$next = null;
			foreach (array_keys(self::$endpoints) as $e) {
				foreach (array(0, 1) as $u) {
					if ($next === null && !isset($tried[$e . '/' . $u])) {
						$next = array($e, $u);
					}
				}
			}
			if ($next !== null && !$this->oneShot) {
				list($this->s['ep'], $this->s['ua']) = $next;
				continue;
			}
			$this->s['ep'] = $ep0;
			$this->s['ua'] = $ua0;
			list($who, $text) = self::sniff($code, $r['h'], $body);
			if ($who !== '' || in_array($code, array(403, 406, 451), true)) {
				throw new OpmBlocked('The old site blocks the migration requests (HTTP ' . $code . ').', $this->diag('blocked', array(
					$who !== '' ? str_replace('%IP%', $this->myAddress(), $text) : 'A firewall or security plugin on the old site refuses the requests. Allow ' . $this->myAddress() . ' there, or turn the protection off for the move.',
					$this->s['seen_agent'] ? '' : 'The plugin may not be installed yet.',
				), $this->s['seen_agent'] ? array('retry', 'slow') : array('retry', 'manual')));
			}
			if ($this->s['seen_agent']) {
				throw new OpmNeedsAgent('The OpenPanel Migrate plugin stopped answering on the old site (HTTP ' . $code . ').', $this->diag('gone', array(
					'A security plugin or the host switched the plugin off, some do that with plugins they don\'t know.',
					'Someone deactivated or deleted it in wp-admin.',
					'The old site was restored from a backup or updated while the copy ran.',
				), array('manual', 'login')));
			}
			throw new OpmNeedsAgent('The OpenPanel Migrate plugin is not active on the old site (admin-ajax.php answered HTTP ' . $code . ').', $this->diag('inactive', array(), array('manual', 'login')));
		}
	}

	private static function frames($body)
	{
		$out = array();
		$pos = 0;
		$len = strlen($body);
		while ($pos < $len) {
			$nl = strpos($body, "\n", $pos);
			if ($nl === false) {
				break;
			}
			$line = substr($body, $pos, $nl - $pos);
			$pos = $nl + 1;
			if ($line === 'END') {
				return $out;
			}
			$f = explode(' ', $line);
			if ($f[0] === 'F' && count($f) === 3) {
				$n = (int) $f[1];
				$out[] = array('F', base64_decode($f[2]), substr($body, $pos, $n));
				$pos += $n;
			} elseif ($f[0] === 'C' && count($f) === 3) {
				$n = (int) $f[1];
				$out[] = array('C', (int) $f[2], substr($body, $pos, $n));
				$pos += $n;
			} elseif ($f[0] === 'H' && count($f) === 2 && $out) {
				if (md5($out[count($out) - 1][2]) !== $f[1]) {
					break;
				}
			} elseif ($f[0] === 'M') {
				$out[] = array('M', isset($f[1]) ? base64_decode($f[1]) : '', '');
			} else {
				break;
			}
		}
		throw new Exception('The old site sent a broken file batch.');
	}

	private function maintenance($on)
	{
		try {
			$this->oneShot = !$on;
			$this->agent('maintenance', array('on' => $on, 'minutes' => 120), false, 30);
			$this->s['maint'] = $on ? time() : 0;
		} catch (OpmCancel $e) {
			$this->oneShot = false;
			throw $e;
		} catch (Exception $e) {
			$this->log('Could not switch maintenance mode on the old site: ' . $e->getMessage());
		}
		$this->oneShot = false;
	}

	// ---- connect and install the agent

	private function discoverBase()
	{
		$src = $this->job['source_url'];
		try {
			list($code, $h, $body, $url) = $this->get($src);
		} catch (OpmCancel $e) {
			throw $e;
		} catch (OpmFail $e) {
			if (empty($this->job['try_http']) || strpos($src, 'https://') !== 0) {
				throw $e;
			}
			$code = 0;
			$body = $e->getMessage();
		}
		// the user typed no scheme and https doesn't answer, so try plain http
		if ($code === 0 && !empty($this->job['try_http']) && strpos($src, 'https://') === 0) {
			$this->log('https://' . substr($src, 8) . ' did not answer (' . $body . '), trying http');
			$src = 'http://' . substr($src, 8);
			list($code, $h, $body, $url) = $this->get($src);
		}
		if ($code === 0) {
			throw new OpmFail('Could not reach ' . $src . ': ' . $body, $this->diag('unreachable', array(
				'The address is wrong, or the site is down.',
				'A firewall on the old host blocks this server.',
				'The domain\'s DNS no longer points at the old host. Use the old host\'s temporary address if it has one.',
			), array('retry')));
		}
		$this->refuseIfBlocked($code, $h, $body, 'The old site\'s front page');
		$base = '';
		if (preg_match_all('#<link\b[^>]*>#i', $body, $m)) {
			foreach ($m[0] as $tag) {
				if (preg_match('#rel=["\']EditURI["\']#i', $tag) && preg_match('#href=["\']([^"\']+)/xmlrpc\.php#i', $tag, $hm)) {
					$base = html_entity_decode($hm[1]);
					break;
				}
			}
		}
		if ($base === '' && preg_match('#(https?:)?//([a-z0-9.\-]+(?::\d+)?)(/[^"\'\s<>]*?)?/wp-includes/#i', $body, $hm)) {
			$base = ($hm[1] ? $hm[1] : parse_url($url, PHP_URL_SCHEME) . ':') . '//' . $hm[2] . (isset($hm[3]) ? $hm[3] : '');
		}
		$host = strtolower((string) parse_url($base, PHP_URL_HOST));
		if ($base === '' || !isset($this->job['pins'][$host])) {
			$p = parse_url($url);
			$base = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . (isset($p['path']) ? $p['path'] : '');
		}
		$this->s['base'] = rtrim($base, '/');
		$this->log('WordPress answers at ' . $this->s['base']);
	}

	private function login()
	{
		$manual = 'Install the plugin by hand instead, the steps are below.';
		$pass = @file_get_contents($this->dir . '/secret');
		if ($pass === false || $pass === '') {
			throw new OpmNeedsAgent('The wp-admin password is no longer stored. Enter it again or install the plugin by hand.', $this->diag('login', array(), array('manual', 'login')));
		}
		$login = $this->s['base'] . '/wp-login.php';
		try {
			list($code, $h, $body, $login) = $this->get($login);
		} catch (OpmCancel $e) {
			throw $e;
		} catch (OpmBlocked $e) {
			throw $e;
		} catch (OpmFail $e) {
			// a hidden login page often answers with a redirect loop
			$code = 0;
			$h = array();
			$body = '';
		}
		// WordPress.com sends wp-login.php to its own login, which needs a WordPress.com account
		if (preg_match('/(^|\.)wordpress\.com$/i', (string) parse_url($this->lastLocation, PHP_URL_HOST))) {
			throw new OpmNeedsAgent('This site is on WordPress.com, which logs in through WordPress.com accounts, so the migrator can\'t log in for you.', $this->diag('login_wpcom', array(
				'On a WordPress.com plan that allows plugins (Business or Commerce), install the plugin by hand from the steps below.',
				'On the free or a lower plan, export the site from Tools > Export in its dashboard and start again with "Export file" as the source. Posts, pages, comments and media come over; the theme and plugins don\'t.',
			), array('manual')));
		}
		$this->refuseIfBlocked($code, $h, $body, 'The wp-admin login page');
		if ($code !== 200 || stripos($body, 'name="log"') === false) {
			throw new OpmNeedsAgent('Could not find the wp-admin login form at ' . $this->s['base'] . '/wp-login.php' . ($code ? ' (HTTP ' . $code . ').' : '.'), $this->diag('login_hidden', array(
				'A security plugin moved the login page to a secret address (WPS Hide Login, iThemes, All In One Security).',
				'The site only allows logins through another service (Jetpack, Google, a company login).',
				'wp-admin only opens from certain addresses on the old host.',
				$manual,
			), array('manual', 'login')));
		}
		if (preg_match('#g-recaptcha|h-captcha|cf-turnstile|captcha#i', $body)) {
			throw new OpmNeedsAgent('The wp-admin login page has a captcha, so the migrator can\'t log in for you.', $this->diag('login_captcha', array($manual), array('manual')));
		}
		$fields = http_build_query(array(
			'log' => $this->job['admin_user'], 'pwd' => $pass, 'rememberme' => 'forever', 'wp-submit' => 'Log In',
			'redirect_to' => $this->s['base'] . '/wp-admin/', 'testcookie' => '1',
		));
		list($code, $h, $body) = $this->req('POST', $login, $fields);
		foreach (isset($h['set-cookie']) ? $h['set-cookie'] : array() as $c) {
			if (strpos($c, 'wordpress_logged_in_') === 0) {
				$this->log('Logged in to wp-admin as ' . $this->job['admin_user']);
				return;
			}
		}
		// the password is only ever tried once, a second wrong try can lock the account or ban this server
		@unlink($this->dir . '/secret');
		$this->refuseIfBlocked($code, $h, $body, 'The wp-admin login');
		if (preg_match('#two[- ]factor|two_factor|2fa|authcode|wfls-token|googleotp|one[- ]time code|verification code#i', $body)) {
			throw new OpmNeedsAgent('This wp-admin account uses two-factor login, so the migrator can\'t log in for you.', $this->diag('login_2fa', array($manual), array('manual')));
		}
		$why = 'HTTP ' . $code;
		if (preg_match('#<div[^>]*id="login_error"[^>]*>(.*?)</div>#is', $body, $m)) {
			$why = trim(html_entity_decode(strip_tags($m[1])));
		}
		if (stripos($why, 'unexpected output') !== false || stripos($why, 'headers already sent') !== false) {
			throw new OpmNeedsAgent('wp-admin on the old site can\'t log anyone in: ' . $why, $this->diag('login_broken', array(
				'Something on the old site prints an error or stray text before WordPress loads (a broken plugin, a damaged wp-config.php or the host\'s own prepend file), and that stops WordPress from setting its login cookie. Logging in from a browser fails the same way.',
				'The copy itself works around this. Put the plugin on the old site with FTP or the old host\'s file manager: unpack the downloaded zip into wp-content/plugins, then add openpanel-migrate/openpanel-migrate.php to the active plugins, or fix the error and log in.',
			), array('manual', 'login')));
		}
		throw new OpmNeedsAgent('wp-admin did not accept the login: ' . $why, $this->diag('login_refused', array(
			'The username or password is wrong. It was tried once only, so the account isn\'t locked.',
			'A security plugin limits logins or has locked this account or address.',
		), array('login', 'manual')));
	}

	private function installAgent()
	{
		$ftp = 'Unpack the downloaded plugin zip and upload the openpanel-migrate folder to wp-content/plugins with FTP or the old host\'s file manager, then activate "OpenPanel Migrate" in wp-admin and click Continue.';
		list($code, , $body) = $this->get($this->s['base'] . '/wp-admin/plugin-install.php?tab=upload');
		if (!preg_match('#<form[^>]*action="[^"]*update\.php\?action=upload-plugin"[^>]*>(.*?)</form>#is', $body, $form) || !preg_match('#name="_wpnonce"\s+value="([a-f0-9]+)"#i', $form[1], $nonce)) {
			throw new OpmNeedsAgent('wp-admin on the old site doesn\'t offer plugin uploads to this user (HTTP ' . $code . ').', $this->diag('upload_blocked', array(
				'The user is not an administrator. Use an administrator account.',
				'The old host turned off plugin installs (DISALLOW_FILE_MODS, common on managed WordPress hosting). ' . $ftp,
			), array('login', 'manual')));
		}
		$fields = array(
			'_wpnonce' => $nonce[1],
			'_wp_http_referer' => '/wp-admin/plugin-install.php?tab=upload',
			'pluginzip' => new CURLFile($this->dir . '/agent.zip', 'application/zip', 'openpanel-migrate.zip'),
			'install-plugin-submit' => 'Install Now',
		);
		list($code, $h, $body) = $this->req('POST', $this->s['base'] . '/wp-admin/update.php?action=upload-plugin', $fields);
		$this->refuseIfBlocked($code, $h, $body, 'Uploading the plugin');
		if (stripos($body, 'request-filesystem-credentials') !== false) {
			throw new OpmNeedsAgent('The old host asks for FTP details to install plugins.', $this->diag('upload_ftp', array(
				'WordPress on the old host can\'t write to its own plugins folder. ' . $ftp,
			), array('manual')));
		}
		// a copy left from an earlier try shows a "Replace current with uploaded" link instead
		if (preg_match('#href="([^"]*update\.php\?action=upload-plugin[^"]*overwrite=update-plugin[^"]*)"#i', $body, $m)) {
			list($code, , $body) = $this->get(self::absolute($this->s['base'] . '/wp-admin/', html_entity_decode($m[1])));
		}
		if (preg_match('#href="([^"]*plugins\.php\?action=activate[^"]*plugin=openpanel-migrate%2Fopenpanel-migrate\.php[^"]*)"#i', $body, $m)) {
			$this->get(self::absolute($this->s['base'] . '/wp-admin/', html_entity_decode($m[1])));
		} elseif ($code !== 200) {
			throw new OpmNeedsAgent('Uploading the plugin failed with HTTP ' . $code . '.', $this->diag('upload_failed', array(
				'A firewall on the old host blocked the upload.',
				'The old host\'s upload size limit or disk space is too small. ' . $ftp,
			), array('manual', 'login')));
		}
		$this->log('Uploaded and activated the OpenPanel Migrate plugin');
	}

	private function unsupported($msg)
	{
		return new OpmFail($msg, $this->diag('unsupported', array(), array()));
	}

	private function connect()
	{
		if ($this->s['agent_ok']) {
			return;
		}
		$this->step('connect', 'Connecting to ' . $this->job['source_url']);
		if ($this->s['base'] === '') {
			$this->discoverBase();
		}
		$info = null;
		if ($this->job['mode'] === 'login') {
			$probe = null;
			try {
				$info = $this->agent('info');
			} catch (OpmNeedsAgent $e) {
				$probe = $e;
			} catch (OpmBlocked $e) {
				$probe = $e;
			}
			if ($probe !== null) {
				$this->step('agent', 'Logging in to wp-admin and installing the OpenPanel Migrate plugin');
				$this->login();
				$this->installAgent();
			}
		}
		if ($info === null) {
			$info = $this->agent('info');
		}
		@unlink($this->dir . '/secret');
		if (!empty($info['multisite'])) {
			$info = $this->pickSubsite($info);
		}
		if (empty($info['mysqli'])) {
			throw $this->unsupported('The old site doesn\'t use mysqli, so its database can\'t be read.');
		}
		// agents before version 3 don't say where the site's root is, it was always ABSPATH then
		if (!isset($info['root'])) {
			$info['root'] = $info['abspath'];
			$info['core'] = '';
		}
		$root = rtrim($info['root'], '/');
		if ($info['content_dir'] !== '' && strpos(rtrim($info['content_dir'], '/') . '/', $root . '/') !== 0) {
			throw $this->unsupported('wp-content lives outside the WordPress folder on the old site (' . $info['content_dir'] . '), which the migrator can\'t move yet.');
		}
		$home = parse_url($info['home']);
		$site = parse_url($info['siteurl']);
		$hp = isset($home['path']) ? trim($home['path'], '/') : '';
		$sp = isset($site['path']) ? trim($site['path'], '/') : '';
		if ($hp !== $sp && $info['core'] === '' && empty($info['network'])) {
			throw $this->unsupported('WordPress runs from its own folder on the old site (home ' . $info['home'] . ', files at ' . $info['siteurl'] . '), and its files could not be found from there.');
		}
		$this->s['info'] = $info;
		$this->s['agent_ok'] = true;
		$this->log('Old site: WordPress ' . $info['wp'] . ', PHP ' . $info['php'] . ', ' . $info['db_server'] . ', home ' . $info['home']);
		if (!$this->s['seen_agent']) {
			$this->s['seen_agent'] = true;
			$this->fitPace(isset($info['limits']) ? (array) $info['limits'] : array());
			if (!empty($this->job['slow'])) {
				$this->slowDown();
			}
			if (isset($info['config']) && $info['config'] === 'built') {
				$this->note('The old host did not allow reading wp-config.php, so a new one was written from the running site\'s settings. Custom lines from the old file are not in it.');
			}
			if (!empty($info['limits']['inline'])) {
				$this->log('Something on the old site prints output before plugins load, working around it');
			}
		}
		if (!empty($this->job['maintenance'])) {
			$this->maintenance(true);
			$this->log('The old site shows a maintenance page to visitors while the copy runs');
		}
		$this->save();
	}

	// a network moves one site at a time, which becomes a normal single site here
	private function pickSubsite($info)
	{
		$net = isset($info['network']) && is_array($info['network']) ? $info['network'] : array();
		$sites = isset($net['sites']) ? (array) $net['sites'] : array();
		$want = isset($this->job['subsite']) ? strtolower(trim((string) $this->job['subsite'])) : '';
		$w = rtrim(preg_replace('#^https?://#', '', $want), '/');
		$id = 0;
		$ids = array();
		foreach ($sites as $st) {
			$ids[] = (int) $st[0];
			if ($want !== '' && ((string) $st[0] === $want || strtolower(rtrim($st[1], '/')) === $w)) {
				$id = (int) $st[0];
			}
		}
		if (!$id) {
			$list = array();
			$pick = array();
			foreach (array_slice($sites, 0, 40) as $st) {
				$list[] = $st[1] . ' (site ' . $st[0] . ')' . (!empty($st[2]) ? ', archived or deleted' : '');
				$pick[] = array((int) $st[0], $st[1]);
			}
			if (count($sites) > 40) {
				$list[] = 'and ' . (count($sites) - 40) . ' more';
			}
			$d = $this->diag('subsite', $list, array('subsite'));
			$d['sites'] = $pick;
			throw new OpmFail($want === '' ? 'This is a WordPress multisite network. Pick the site to move, it becomes a normal single site here.' : 'The network has no site ' . $want . '.', $d);
		}
		$info = $this->agent('info', array('blog' => $id));
		if (empty($info['network']['blog'])) {
			throw $this->unsupported('The network did not give the details of site ' . $id . '.');
		}
		$b = $info['network']['blog'];
		$this->s['ms'] = array(
			'id' => $id, 'ids' => $ids, 'main' => $id === (int) $info['network']['main'], 'base' => $info['prefix'], 'prefix' => $b['prefix'],
			'upload_rel' => (string) $b['upload_rel'], 'upload_url' => (string) $b['upload_url'], 'subdomains' => !empty($info['network']['subdomains']),
			'super_admins' => (array) $info['network']['super_admins'], 'network_plugins' => (array) $info['network']['network_plugins'],
		);
		$info['home'] = $b['home'];
		$info['siteurl'] = $b['siteurl'];
		$info['admin_email'] = $b['admin_email'];
		$info['plugins'] = array_values(array_unique(array_merge((array) $b['plugins'], (array) $info['network']['network_plugins'])));
		$this->log('Moving site ' . $id . ' (' . $b['home'] . ') of the multisite network as a single site');
		return $info;
	}

	// the tables of the one network site being moved, and the names they get as a single site
	private function msTables($tables)
	{
		$ms = $this->s['ms'];
		$base = $ms['base'];
		$global = array('blogs', 'blogmeta', 'site', 'sitemeta', 'signups', 'registration_log', 'blog_versions', 'sitecategories');
		$out = array();
		foreach ($tables as $t) {
			$rest = (string) substr($t['name'], strlen($base));
			if ($ms['main']) {
				if (in_array($rest, $global, true) || (preg_match('/^(\d+)_/', $rest, $m) && in_array((int) $m[1], $ms['ids'], true))) {
					continue;
				}
				$out[] = $t;
			} elseif ($rest === 'users' || $rest === 'usermeta') {
				$out[] = $t;
			} elseif (strpos($t['name'], $ms['prefix']) === 0) {
				$t['local'] = $base . substr($t['name'], strlen($ms['prefix']));
				$out[] = $t;
			}
		}
		return $out;
	}

	// stops before copying anything when the site clearly won't fit
	private function preflight()
	{
		if ($this->s['checked']) {
			return;
		}
		$f = $this->s['files'];
		$need = (int) $f['bytes'] + (int) (isset($this->s['info']['db_bytes']) ? $this->s['info']['db_bytes'] : 0);
		$free = @disk_free_space($this->dir);
		$quota = isset($this->job['quota_free']) ? (float) $this->job['quota_free'] : -1;
		$inodes = isset($this->job['inodes_free']) ? (float) $this->job['inodes_free'] : -1;
		$room = $quota >= 0 && ($free === false || $quota < $free) ? $quota : $free;
		$this->log('The old site needs about ' . round($need / 1048576) . ' MB' . ($room !== false ? ', ' . round($room / 1048576) . ' MB is free here' : ''));
		if ($room !== false && $need * 1.05 > $room) {
			throw new OpmFail('The old site needs about ' . round($need / 1048576) . ' MB and this account has ' . round($room / 1048576) . ' MB free.', $this->diag('disk', array(
				'The hosting plan here is too small for the site. Free up space or move to a bigger plan, then try again; nothing copied so far is lost.',
				'The size includes everything under the WordPress folder on the old host. Big backup archives or other sites stored there count too, delete them on the old site if they aren\'t needed.',
			), array('retry')));
		}
		if ($inodes >= 0 && $f['count'] * 1.02 > $inodes) {
			throw new OpmFail('The old site has ' . $f['count'] . ' files and this account may only create ' . (int) $inodes . ' more.', $this->diag('disk', array(
				'The hosting plan here limits the number of files (inodes). Free some up or move to a bigger plan, then try again.',
			), array('retry')));
		}
		$this->s['checked'] = true;
	}

	// ---- database

	private function dbConnect()
	{
		if ($this->db) {
			return $this->db;
		}
		$d = $this->job['db'];
		$db = mysqli_init();
		$host = $d['host'];
		$sock = null;
		if ($host === 'localhost') {
			$host = null;
			$sock = '/var/run/mysqld/mysqld.sock';
		}
		$ok = false;
		for ($i = 0; $i < 40 && !$ok; $i++) {
			$ok = @mysqli_real_connect($db, $host, $d['user'], $d['pass'], $d['name'], 3306, $sock);
			if (!$ok) {
				$this->wait(3, $i === 3 ? 'Waiting for the new database to answer' : '');
				$db = mysqli_init();
			}
		}
		if (!$ok) {
			throw new OpmFail('Could not connect to the new database: ' . mysqli_connect_error(), $this->diag('import', array('The database service of this account is stopped or still starting.'), array('retry')));
		}
		$charset = $this->s['info'] && !empty($this->s['info']['charset']) ? $this->s['info']['charset'] : 'utf8mb4';
		if (!@mysqli_set_charset($db, $charset)) {
			mysqli_set_charset($db, 'utf8mb4');
		}
		foreach (array("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'", 'SET FOREIGN_KEY_CHECKS = 0', 'SET UNIQUE_CHECKS = 0') as $q) {
			mysqli_query($db, $q);
		}
		$this->db = $db;
		return $db;
	}

	// runs a statement, reconnecting when the database restarted underneath us
	private function q($sql)
	{
		for ($try = 0; ; $try++) {
			$db = $this->dbConnect();
			try {
				if (@mysqli_query($db, $sql)) {
					return 0;
				}
				$no = mysqli_errno($db);
			} catch (Throwable $e) {
				$no = 2006;
			}
			if (!in_array($no, array(2002, 2006, 2013, 1053, 1927), true) || $try >= 3) {
				return $no ? $no : 1;
			}
			try {
				@mysqli_close($db);
			} catch (Throwable $e) {
			}
			$this->db = null;
			$this->log('The new database dropped the connection, connecting again');
		}
	}

	private function exec($sql, $what)
	{
		$no = $this->q($sql);
		if (!$no) {
			return;
		}
		$err = mysqli_error($this->dbConnect());
		if (in_array($no, array(1021, 1041, 1114), true) || stripos($err, 'disk') !== false || stripos($err, 'quota') !== false) {
			throw new OpmFail('Importing ' . $what . ' failed, this account is out of disk space: ' . $err, $this->diag('disk', array(
				'The hosting plan here is full. Free up space or move to a bigger plan, then try again; the copy carries on where it stopped.',
			), array('retry')));
		}
		throw new OpmFail('Importing ' . $what . ' failed: ' . $err, $this->diag('import', array(
			'The old database holds something this server\'s database version does not accept.',
			$no === 1153 ? 'One row is bigger than this server\'s max_allowed_packet.' : '',
		), array('retry', 'skip')));
	}

	// tries the table as it is, then without the things only the old database server knows
	private function createTable($name, $sql)
	{
		$this->q('DROP TABLE IF EXISTS `' . str_replace('`', '``', $name) . '`');
		$fixes = array(
			'collations' => function ($s) {
				$s = preg_replace('/utf8mb4_(0900|uca1400)_\w+/', 'utf8mb4_unicode_ci', $s);
				$s = preg_replace('/utf8mb3_(uca1400)_\w+/', 'utf8mb3_unicode_ci', $s);
				return preg_replace('/\butf8mb3\b/', 'utf8', $s);
			},
			'newer-server options' => function ($s) {
				$s = preg_replace('#/\*!8\d{4} .*?\*/#s', '', $s);
				return preg_replace('/\s(IN)?VISIBLE\b/', '', $s);
			},
			'storage engine' => function ($s) {
				$s = preg_replace('/ENGINE=(Aria|MyRocks|RocksDB|TokuDB|Mroonga|ColumnStore|Spider|CONNECT|S3|Archive|Federated)\b/i', 'ENGINE=InnoDB', $s);
				return preg_replace('/\s(PAGE_CHECKSUM|TRANSACTIONAL|PAGE_COMPRESSED|PAGE_COMPRESSION_LEVEL|ENCRYPTED|ENCRYPTION_KEY_ID|ENCRYPTION)=\S+/i', '', $s);
			},
			'row format' => function ($s) {
				return preg_replace('/\s(ROW_FORMAT|KEY_BLOCK_SIZE)=\w+/i', '', $s);
			},
			'partitions' => function ($s) {
				return preg_replace('#\s*(/\*!\d+\s*)?PARTITION BY .*$#s', '', $s);
			},
		);
		$err = $this->q($sql);
		$used = array();
		foreach ($fixes as $label => $fix) {
			if (!$err) {
				break;
			}
			$next = $fix($sql);
			if ($next === $sql) {
				continue;
			}
			$sql = $next;
			$used[] = $label;
			$err = $this->q($sql);
		}
		if ($err) {
			throw new OpmFail('Creating table ' . $name . ' failed: ' . mysqli_error($this->dbConnect()), $this->diag('import', array(
				'The table uses a feature of the old database server that this one doesn\'t have.',
			), array('retry', 'skip')));
		}
		if ($used) {
			$this->log('Table ' . $name . ' was created without the old server\'s ' . implode(', ', $used));
		}
	}

	// first column of the first row, or null; survives a database that restarted
	private function value($sql)
	{
		for ($try = 0; $try < 3; $try++) {
			$db = $this->dbConnect();
			try {
				$res = @mysqli_query($db, $sql);
			} catch (Throwable $e) {
				$res = false;
			}
			if ($res) {
				$row = mysqli_fetch_row($res);
				return $row ? $row[0] : null;
			}
			if (!in_array(@mysqli_errno($db), array(0, 2002, 2006, 2013, 1053, 1927), true)) {
				return null;
			}
			$this->db = null;
		}
		return null;
	}

	// fetches a cell that was too big for one answer, piece by piece
	private function bigCell($table, $key, $col, $chars, $local = null)
	{
		$remote = $table;
		$table = $local === null ? $table : $local;
		$packet = (int) $this->value('SELECT @@max_allowed_packet');
		if ($packet <= 0) {
			$packet = 16777216;
		}
		$qt = '`' . str_replace('`', '``', $table) . '`';
		$qc = '`' . str_replace('`', '``', $col) . '`';
		// the key is one number, or one per column when the primary key has several
		$keys = array_values((array) $key);
		$cond = array();
		$res = mysqli_query($this->dbConnect(), 'SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'' . mysqli_real_escape_string($this->dbConnect(), $table) . '\' AND CONSTRAINT_NAME = \'PRIMARY\' ORDER BY ORDINAL_POSITION');
		while ($res && ($r = mysqli_fetch_row($res))) {
			$i = count($cond);
			$v = isset($keys[$i]) ? preg_replace('/[^0-9\-]/', '', (string) $keys[$i]) : '';
			$cond[] = '`' . str_replace('`', '``', $r[0]) . '` = ' . ($v === '' ? '0' : $v);
		}
		if (!$cond || count($cond) !== count($keys)) {
			$this->log('A large value of ' . $table . '.' . $col . ' could not be matched to its row here, left empty');
			$this->note('One large value in ' . $table . '.' . $col . ' could not be copied and was left empty.');
			return;
		}
		$where = ' WHERE ' . implode(' AND ', $cond);
		if ($chars > $packet * 0.9) {
			$this->log('A value of ' . $table . '.' . $col . ' (' . round($chars / 1048576) . ' MB) is bigger than this server stores in one value (' . round($packet / 1048576) . ' MB), left empty');
			$this->note('One value in ' . $table . '.' . $col . ' is bigger than this server\'s database accepts (max_allowed_packet ' . round($packet / 1048576) . ' MB) and was left empty.');
			return;
		}
		$this->log('Copying a ' . $chars . '-character value of ' . $table . '.' . $col . ' in pieces');
		// a piece applied twice after a dropped connection shows up as a wrong length, then the value is copied once more
		for ($pass = 0; $pass < 2; $pass++) {
			if ($pass) {
				$this->exec('UPDATE ' . $qt . ' SET ' . $qc . " = ''" . $where, $table);
			}
			$off = 0;
			while ($off < $chars) {
				$sz = $this->sizes();
				$body = $this->agent('cell', array('table' => $remote, 'key' => $key, 'col' => $col, 'off' => $off, 'len' => max(32768, (int) ($sz['batch'] / 4))), true);
				$at = strrpos($body, '-- OPM ');
				$meta = $at === false ? null : json_decode(substr($body, $at + 7, strpos($body, "\n", $at) - $at - 7), true);
				if (!is_array($meta) || empty($meta['got'])) {
					break;
				}
				$this->exec(self::retarget(rtrim(substr($body, 0, $at), ";\n"), $remote, $table), $table);
				$off += (int) $meta['got'];
			}
			$have = (int) $this->value('SELECT CHAR_LENGTH(' . $qc . ') FROM ' . $qt . $where);
			if ($have === $chars) {
				return;
			}
		}
		$this->log('The value of ' . $table . '.' . $col . ' did not arrive whole (' . $have . ' of ' . $chars . ' characters)');
		$this->note('One large value in ' . $table . '.' . $col . ' could not be stored whole on this server.');
	}

	private function localCount($name)
	{
		$n = $this->value('SELECT COUNT(*) FROM `' . str_replace('`', '``', $name) . '`');
		return $n === null ? -1 : (int) $n;
	}

	// the name a table gets here: renamed for a network site, and a side table while a sync copies it again
	private function localName($t)
	{
		$name = isset($t['local']) ? $t['local'] : $t['name'];
		if (!empty($this->s['db']['shadow'])) {
			return $this->s['info']['prefix'] . 'opmsync_' . substr(md5($name), 0, 8);
		}
		return $name;
	}

	// statements from the old site name its table, here it may be called something else
	private static function retarget($sql, $from, $to)
	{
		if ($from === $to) {
			return $sql;
		}
		foreach (array('REPLACE INTO ', 'UPDATE ') as $verb) {
			$head = $verb . '`' . str_replace('`', '``', $from) . '`';
			if (strncmp($sql, $head, strlen($head)) === 0) {
				return $verb . '`' . str_replace('`', '``', $to) . '`' . substr($sql, strlen($head));
			}
		}
		return $sql;
	}

	// a constraint name is unique in the whole database, so a renamed copy lets the server pick its own
	private static function retargetSchema($sql, $from, $to)
	{
		if ($from === $to) {
			return $sql;
		}
		$head = 'CREATE TABLE `' . str_replace('`', '``', $from) . '`';
		if (strncmp($sql, $head, strlen($head)) === 0) {
			$sql = 'CREATE TABLE `' . str_replace('`', '``', $to) . '`' . substr($sql, strlen($head));
		}
		return preg_replace('/CONSTRAINT `(?:[^`]|``)+` (FOREIGN KEY|CHECK)/', '$1', $sql);
	}

	// copying from a running site through the plugin, not from a file
	private function live()
	{
		return empty($this->job['source']);
	}

	// what the table looks like on the old site right now, so a later sync can tell whether it changed
	private function remember($names)
	{
		try {
			$this->oneShot = true;
			$r = $this->agent('sums', array('tables' => array_values($names)), false, 120);
			$this->oneShot = false;
			// a sync's sums only count once its tables are swapped in
			$key = !empty($this->s['db']['shadow']) ? 'pending_sums' : 'sums';
			foreach (isset($r['sums']) ? (array) $r['sums'] : array() as $name => $sum) {
				$this->s['db'][$key][$name] = $sum;
			}
		} catch (OpmCancel $e) {
			throw $e;
		} catch (Exception $e) {
			$this->oneShot = false;
		}
	}

	// copies one table; false means it changed underneath and has to be copied again
	private function copyTable($t, $n)
	{
		$d = &$this->s['db'];
		$this->item = array('kind' => 'table', 'name' => $t['name']);
		if (!empty($t['view'])) {
			$d['views']++;
			$this->log('Skipping view ' . $t['name']);
			return true;
		}
		if (in_array($t['name'], $this->s['skip']['tables'], true)) {
			return true;
		}
		$local = $this->localName($t);
		if (!$d['created']) {
			if ($this->live()) {
				$this->remember(array($t['name']));
			}
			$schema = $this->agent('schema', array('table' => $t['name']));
			$this->createTable($local, self::retargetSchema($schema['sql'], $t['name'], $local));
			$d['created'] = true;
			$this->s['message'] = 'Copying table ' . $t['name'] . ' (' . ($d['i'] + 1) . ' of ' . $n . ')';
			$this->save();
		}
		do {
			$this->checkCancel();
			$body = $this->agent('rows', array('table' => $t['name'], 'cursor' => $d['cursor']), true);
			$at = strrpos($body, '-- OPM ');
			$meta = $at === false || ($at > 0 && $body[$at - 1] !== "\n") ? null : json_decode(substr($body, $at + 7, strpos($body, "\n", $at) - $at - 7), true);
			if (!is_array($meta)) {
				throw new OpmFail('The old site sent broken rows for ' . $t['name'], $this->diag('source', array(), array('retry', 'skip')));
			}
			foreach (explode("\n", substr($body, 0, $at)) as $stmt) {
				if ($stmt !== '') {
					$this->exec(self::retarget(rtrim($stmt, ';'), $t['name'], $local), $t['name']);
				}
			}
			foreach (isset($meta['big']) ? (array) $meta['big'] : array() as $b) {
				$this->bigCell($t['name'], $b[0], $b[1], (int) $b[2], $local);
			}
			$d['cursor'] = $meta['cursor'];
			$d['rows'] += (int) $meta['rows'];
			$d['trows'] += (int) $meta['rows'];
			$this->save();
		} while (empty($meta['done']));

		// a site that is written to while it is copied can end up a few rows short; small tables just get copied again
		try {
			$this->oneShot = true;
			$c = $this->agent('count', array('table' => $t['name']), false, 60);
			$this->oneShot = false;
			$have = $this->localCount($local);
			// a table with no numeric key is read by position, so any write during the copy can repeat or drop rows
			$moved = is_array($d['cursor']) && isset($d['cursor']['stamp'], $c['stamp']) && $c['stamp'] !== $d['cursor']['stamp'];
			if (isset($c['rows']) && $have >= 0 && ((int) $c['rows'] !== $have || $moved)) {
				if ($d['pass'] < 1 && (int) $c['rows'] <= 200000) {
					$this->log($t['name'] . ' changed while it was copied (' . $c['rows'] . ' rows there, ' . $have . ' here), copying it again');
					$d['pass']++;
					$d['created'] = false;
					$d['cursor'] = null;
					$d['rows'] -= $d['trows'];
					$d['trows'] = 0;
					return false;
				}
				$d['changed'][] = $t['name'];
				$this->log($t['name'] . ' was being written to during the copy (' . $c['rows'] . ' rows on the old site, ' . $have . ' here)');
			}
		} catch (OpmCancel $e) {
			throw $e;
		} catch (Exception $e) {
			$this->oneShot = false;
		}
		return true;
	}

	private function tableExists($name)
	{
		return (int) $this->value("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . mysqli_real_escape_string($this->dbConnect(), $name) . "'") > 0;
	}

	// a table a sync copied again gets the same address changes finalize made, and waits beside the live one
	private function prepShadow($t)
	{
		$shadow = $this->localName($t);
		$real = isset($t['local']) ? $t['local'] : $t['name'];
		if (!$this->tableExists($shadow)) {
			return;
		}
		foreach ($this->s['pairs'] as $pair) {
			// a named table that WordPress doesn't know is only found with --all-tables
			list($rc, $out) = $this->wp(array('search-replace', $pair[0], $pair[1], $shadow, '--all-tables', '--skip-columns=guid', '--report-changed-only'));
			if ($rc !== 0) {
				throw new Exception('Changing the site address in ' . $real . ' failed: ' . $out);
			}
		}
		$this->s['db']['pending'][$shadow] = $real;
	}

	// all the tables a sync copied go live in one RENAME, so a stopped sync never leaves half of them new
	private function swapAll()
	{
		$pending = isset($this->s['db']['pending']) ? (array) $this->s['db']['pending'] : array();
		$q = function ($n) {
			return '`' . str_replace('`', '``', $n) . '`';
		};
		$moves = array();
		$olds = array();
		foreach ($pending as $shadow => $real) {
			if (!$this->tableExists($shadow)) {
				continue;
			}
			if ($this->tableExists($real)) {
				$old = $this->s['info']['prefix'] . 'opmold_' . substr(md5($real), 0, 8);
				$this->q('DROP TABLE IF EXISTS ' . $q($old));
				$moves[] = $q($real) . ' TO ' . $q($old);
				$olds[] = $old;
			}
			$moves[] = $q($shadow) . ' TO ' . $q($real);
		}
		if ($moves) {
			$this->exec('RENAME TABLE ' . implode(', ', $moves), 'the synced tables');
		}
		foreach ($olds as $old) {
			$this->q('DROP TABLE IF EXISTS ' . $q($old));
		}
		foreach ($pending as $real) {
			if (!in_array($real, $this->s['sync']['tables'], true)) {
				$this->s['sync']['tables'][] = $real;
			}
		}
		$sums = isset($this->s['db']['pending_sums']) ? (array) $this->s['db']['pending_sums'] : array();
		$this->s['db']['sums'] = array_merge(isset($this->s['db']['sums']) ? (array) $this->s['db']['sums'] : array(), $sums);
		$this->s['db']['pending'] = array();
		$this->s['db']['pending_sums'] = array();
		if ($pending) {
			$this->log('Tables updated from the old site: ' . implode(', ', array_values($pending)));
		}
		$this->save();
	}

	private function database()
	{
		if ($this->s['db']['done']) {
			return;
		}
		$d = &$this->s['db'];
		if ($d['tables'] === null) {
			$this->step('database', 'Reading the list of database tables');
			$t = $this->agent('tables');
			$d['tables'] = $this->s['ms'] ? $this->msTables($t['tables']) : $t['tables'];
			$d['other'] = (int) $t['other'];
			if ($d['other']) {
				$this->log('Skipping ' . $d['other'] . ' tables without the ' . $this->s['info']['prefix'] . ' prefix, they belong to something else in the same database');
			}
		}
		$this->step('database', 'Copying the database');
		$n = count($d['tables']);
		while ($d['i'] < $n) {
			if ($this->copyTable($d['tables'][$d['i']], $n)) {
				if ($d['shadow']) {
					$this->prepShadow($d['tables'][$d['i']]);
				}
				$d['i']++;
				$d['created'] = false;
				$d['cursor'] = null;
				$d['pass'] = 0;
				$d['trows'] = 0;
			}
		}
		$this->item = null;
		$d['done'] = true;
		if ($d['changed']) {
			$this->note('These tables changed on the old site while they were copied, so the newest rows may be missing: ' . implode(', ', array_unique($d['changed'])) . '. For a shop or a busy site, run the migration with maintenance mode on.');
		}
		foreach ($this->s['skip']['tables'] as $name) {
			$this->note('Table ' . $name . ' was skipped partway on request, its data is incomplete.');
		}
		$this->log('Database copied: ' . $n . ' tables, ' . $d['rows'] . ' rows');
		$this->save();
	}

	// ---- files

	// a name that isn't valid UTF-8 arrives as // plus base64; the manifest, state and skip list keep that form
	private static function raw($wire)
	{
		if (!is_string($wire) || strncmp($wire, '//', 2) !== 0) {
			return $wire;
		}
		$raw = base64_decode(substr($wire, 2), true);
		return $raw === false ? '' : $raw;
	}

	// the same name readable in a log line, bad bytes read as Latin-1 since that is what old uploads are
	private static function show($wire)
	{
		$parts = explode('/', (string) self::raw($wire));
		foreach ($parts as $i => $seg) {
			if (@preg_match('//u', $seg) === 1) {
				continue;
			}
			$out = '';
			for ($j = 0, $n = strlen($seg); $j < $n; $j++) {
				$b = ord($seg[$j]);
				$out .= $b < 0x80 ? $seg[$j] : ($b < 0xA0 ? '?' : chr(0xC0 | ($b >> 6)) . chr(0x80 | ($b & 0x3F)));
			}
			$parts[$i] = $out;
		}
		return implode('/', $parts);
	}

	private static function safeRel($p)
	{
		$p = self::raw($p);
		if (!is_string($p) || $p === '' || $p[0] === '/' || strpos($p, "\0") !== false) {
			return false;
		}
		foreach (explode('/', $p) as $seg) {
			if ($seg === '' || $seg === '.' || $seg === '..') {
				return false;
			}
		}
		return true;
	}

	private function stage($rel)
	{
		return $this->dir . '/files/' . self::raw($rel);
	}

	private function diskFull($rel)
	{
		return new OpmFail('Could not write ' . self::show($rel) . ', this account is out of disk space or files.', $this->diag('disk', array(
			'The hosting plan here is full. Free up space or move to a bigger plan, then try again; the copy carries on where it stopped.',
		), array('retry')));
	}

	private static function wire($raw)
	{
		return $raw === '' || @preg_match('//u', $raw) === 1 ? $raw : '//' . base64_encode($raw);
	}

	// wp-content below the site's root on the old site
	private function contentRel()
	{
		$info = $this->s['info'];
		$root = rtrim(isset($info['root']) ? $info['root'] : $info['abspath'], '/');
		if ($info['content_dir'] !== '' && strpos($info['content_dir'], $root . '/') === 0) {
			return trim(substr($info['content_dir'], strlen($root)), '/');
		}
		return 'wp-content';
	}

	// where a file of the old site goes here; false when it belongs to another site of a network
	private function mapPath($rel)
	{
		$ms = $this->s['ms'];
		if (!$ms) {
			return $rel;
		}
		$raw = (string) self::raw($rel);
		$c = $this->contentRel();
		$uploads = $c . '/uploads';
		$up = rtrim($ms['upload_rel'], '/');
		if (!$ms['main'] && $up !== '' && $up !== $uploads && ($raw === $up || strpos($raw, $up . '/') === 0)) {
			return self::wire($uploads . substr($raw, strlen($up)));
		}
		foreach (array($uploads . '/sites', $c . '/blogs.dir') as $other) {
			if ($raw === $other || strpos($raw, $other . '/') === 0) {
				return false;
			}
		}
		if (!$ms['main'] && $up !== $uploads && ($raw === $uploads || strpos($raw, $uploads . '/') === 0)) {
			return false;
		}
		return $rel;
	}

	private function listFiles()
	{
		$f = &$this->s['files'];
		if ($f['listed']) {
			return;
		}
		$this->step('files', 'Listing the site\'s files');
		$fh = fopen($this->dir . '/' . $f['manifest'], 'c+');
		ftruncate($fh, $f['msize']);
		fseek($fh, $f['msize']);
		while (true) {
			$this->checkCancel();
			$r = $this->agent('list', array('cursor' => $f['cursor']));
			$entries = isset($r['entries']) ? $r['entries'] : array();
			foreach ($entries as $e) {
				list($path, $type, $size) = $e;
				$shown = self::show($path);
				$local = $type === 'f' || $type === 'd' ? $this->mapPath($path) : $path;
				if ($local === false) {
					continue;
				}
				if ($type === 'f' || $type === 'd') {
					$line = array($path, $type, (int) $size, isset($e[3]) ? (int) $e[3] : 0);
					if ($local !== $path) {
						$line[] = $local;
					}
					fwrite($fh, json_encode($line) . "\n");
					if ($type === 'f') {
						$f['count']++;
						$f['bytes'] += (int) $size;
					}
				} elseif ($type === 'k') {
					$f['core_links']++;
				} elseif ($type === 'l') {
					if ($f['links']++ < 20) {
						$this->log('Skipping symlink ' . $shown);
					}
				} elseif ($type === 'u') {
					if ($f['unreadable']++ < 50) {
						$this->log('PHP on the old host may not read ' . $shown . ', skipped');
					}
				} elseif ($type === 'x') {
					$f['nested'][] = $path;
					$this->log('Skipping ' . $shown . ', it is another WordPress site');
				} elseif ($type === 'e') {
					$this->log('Could not read folder ' . ($path === '' ? '/' : $shown) . ' on the old site');
					if ($path === '') {
						throw new OpmFail('PHP on the old host can\'t list the site\'s own folder.', $this->diag('limit', array(
							'The old host turned off the PHP functions that list folders (scandir and opendir), or open_basedir shuts PHP out of the WordPress folder.',
						), array('retry')));
					}
				}
			}
			fflush($fh);
			$f['msize'] = ftell($fh);
			if (!empty($r['done'])) {
				break;
			}
			if (!$entries) {
				throw new OpmFail('The old site\'s file list stopped moving.', $this->diag('limit', array('One folder on the old site is too big to list within the old host\'s time limit.'), array('retry')));
			}
			$f['cursor'] = $entries[count($entries) - 1][0];
			$this->s['message'] = 'Listing the site\'s files (' . $f['count'] . ' so far)';
			$this->save();
		}
		fclose($fh);
		$f['listed'] = true;
		$this->log('Found ' . $f['count'] . ' files, ' . round($f['bytes'] / 1048576, 1) . ' MB');
		$this->save();
	}

	private function writeStaged($rel, $data)
	{
		$to = $this->stage($rel);
		if (!is_dir(dirname($to))) {
			@mkdir(dirname($to), 0755, true);
		}
		$tmp = $to . '.opm-tmp';
		if (@file_put_contents($tmp, $data) !== strlen($data) || !rename($tmp, $to)) {
			@unlink($tmp);
			throw $this->diskFull($rel);
		}
	}

	// the old site sends as many of the batch as fit its limits, so keep asking until none are left
	private function flushBatch(&$batch)
	{
		$want = $batch;
		while ($want) {
			reset($want);
			$this->item = array('kind' => 'file', 'name' => key($want), 'label' => self::show(key($want)));
			$got = 0;
			foreach ($this->agent('files', array('paths' => array_keys($want)), 'frames') as $fr) {
				if (!isset($want[$fr[1]])) {
					continue;
				}
				$local = $want[$fr[1]];
				unset($want[$fr[1]]);
				$got++;
				if ($fr[0] === 'M') {
					$this->s['files']['missing']++;
					$this->log('Gone or unreadable on the old site, skipped: ' . self::show($fr[1]));
					continue;
				}
				$this->writeStaged($local, $fr[2]);
				$this->s['files']['done_count']++;
				$this->s['files']['done_bytes'] += strlen($fr[2]);
			}
			if (!$got) {
				throw new OpmFail('The old site sent none of the files it was asked for.', $this->diag('limit', array('PHP on the old host can\'t read this file within its limits.'), array('retry', 'skip')));
			}
		}
		$this->item = null;
		$batch = array();
	}

	private function bigFile($rel, $local = null)
	{
		$f = &$this->s['files'];
		$shown = self::show($rel);
		$this->item = array('kind' => 'file', 'name' => $rel, 'label' => $shown);
		$to = $this->stage($local === null ? $rel : $local);
		if (!is_dir(dirname($to))) {
			@mkdir(dirname($to), 0755, true);
		}
		$part = $to . '.opm-part';
		if ($f['part'] !== $rel) {
			@unlink($part);
			$f['part'] = $rel;
		}
		clearstatcache();
		$off = file_exists($part) ? filesize($part) : 0;
		while (true) {
			$this->checkCancel();
			$fr = $this->agent('chunk', array('path' => $rel, 'offset' => $off), 'frames');
			if (!$fr || $fr[0][0] === 'M') {
				@unlink($part);
				$f['part'] = '';
				$f['missing']++;
				$this->log('Gone or unreadable on the old site, skipped: ' . $shown);
				$this->item = null;
				return;
			}
			list(, $total, $data) = $fr[0];
			if ($data !== '' && @file_put_contents($part, $data, FILE_APPEND) !== strlen($data)) {
				throw $this->diskFull($rel);
			}
			$off += strlen($data);
			$f['done_bytes'] += strlen($data);
			$this->s['message'] = 'Copying ' . $shown . ' (' . round($off / 1048576) . ' of ' . round($total / 1048576) . ' MB)';
			$this->save();
			// a file that shrank or is still being written ends where the old site says it ends
			if ($data === '' || $off >= $total) {
				break;
			}
		}
		rename($part, $to);
		$f['part'] = '';
		$f['done_count']++;
		$this->item = null;
	}

	private function files()
	{
		$this->listFiles();
		$this->preflight();
		$f = &$this->s['files'];
		if ($f['done']) {
			return;
		}
		$this->step('files', $this->s['sync'] ? 'Copying new and changed files' : 'Copying files');
		$skip = array_flip($this->s['skip']['files']);
		$fh = fopen($this->dir . '/' . $f['copy'], 'r');
		fseek($fh, $f['moff']);
		$batch = array();
		$size = 0;
		while (($line = fgets($fh)) !== false) {
			$e = json_decode($line, true);
			if (!is_array($e) || !self::safeRel($e[0]) || isset($skip[$e[0]])) {
				continue;
			}
			$local = isset($e[4]) ? $e[4] : $e[0];
			if (!self::safeRel($local)) {
				continue;
			}
			if ($e[1] === 'd') {
				if (!is_dir($this->stage($local)) && !@mkdir($this->stage($local), 0755, true)) {
					throw $this->diskFull($local);
				}
				continue;
			}
			$sz = $this->sizes();
			if ($e[2] > min(2097152, $sz['batch'] / 2)) {
				$this->flushBatch($batch);
				$this->bigFile($e[0], $local);
				$size = 0;
			} else {
				$batch[$e[0]] = $local;
				$size += $e[2];
				if (count($batch) < 200 && $size < $sz['batch']) {
					continue;
				}
				$this->flushBatch($batch);
				$size = 0;
			}
			// everything read so far is on disk now
			$f['moff'] = ftell($fh);
			$this->s['message'] = 'Copying files (' . $f['done_count'] . ' of ' . $f['count'] . ')';
			$this->checkCancel();
			$this->save();
		}
		$this->flushBatch($batch);
		fclose($fh);
		$f['done'] = true;
		if ($f['missing'] || $f['unreadable']) {
			$this->note(($f['missing'] + $f['unreadable']) . ' files could not be read on the old site and were left out, the log lists them.');
		}
		if ($f['links'] && !$this->s['sync']) {
			$this->note($f['links'] . ' symlinks on the old site were not copied. If uploads or plugins were linked from another place there, copy that place by hand.');
		}
		foreach ($this->s['skip']['files'] as $name) {
			$this->note('File ' . self::show($name) . ' was skipped on request.');
		}
		$this->log('Files copied: ' . $f['done_count'] . ' files, ' . round($f['done_bytes'] / 1048576, 1) . ' MB' . ($f['missing'] ? ', ' . $f['missing'] . ' gone on the old site' : '') . ($f['links'] ? ', ' . $f['links'] . ' symlinks skipped' : ''));
		$this->save();
	}

	// ---- finalize

	// WordPress's own folder here: the docroot, or the folder below it the old site kept its core in
	private function wpPath()
	{
		$core = isset($this->s['info']['core']) ? trim((string) $this->s['info']['core'], '/') : '';
		return rtrim($this->job['docroot'], '/') . ($core !== '' && self::safeRel($core) ? '/' . $core : '');
	}

	// runs wp-cli and keeps the heartbeat going, an import or a search-replace on a big site takes a while; $show puts its last line on the page
	private function wp($args, $plugins = false, $path = null, $show = false)
	{
		$cmd = escapeshellarg(PHP_BINARY) . ' -d memory_limit=512M -d disable_functions= -d open_basedir=none -d display_errors=0 /usr/local/bin/wp';
		foreach ($args as $a) {
			$cmd .= ' ' . escapeshellarg($a);
		}
		$cmd .= ' --path=' . escapeshellarg($path === null ? $this->wpPath() : $path) . ' --allow-root' . ($plugins ? '' : ' --skip-plugins --skip-themes') . ' 2>&1';
		$proc = proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w')), $pipes);
		if (!is_resource($proc)) {
			return array(1, 'could not start wp-cli');
		}
		stream_set_blocking($pipes[1], false);
		$out = '';
		while (true) {
			$r = array($pipes[1]);
			$w = null;
			$x = null;
			if (@stream_select($r, $w, $x, 5) > 0) {
				$chunk = fread($pipes[1], 65536);
				if ($chunk === false || ($chunk === '' && feof($pipes[1]))) {
					break;
				}
				$out .= $chunk;
				// only the end is kept, an import of thousands of posts prints a line for each
				if (strlen($out) > 1048576) {
					$out = substr($out, -262144);
				}
				if ($show && ($nl = strrpos(rtrim($out), "\n")) !== false) {
					$this->s['message'] = substr(trim(substr($out, $nl + 1)), 0, 200);
				}
			} elseif (feof($pipes[1])) {
				break;
			}
			if (!$this->ignoreCancel && $this->cancelled()) {
				proc_terminate($proc);
			}
			$this->beat();
		}
		fclose($pipes[1]);
		$rc = proc_close($proc);
		return array($rc, trim($out));
	}

	// moves staged entries into the docroot, merging into folders that are already there
	private function merge($src, $dst)
	{
		if (!is_dir($dst)) {
			mkdir($dst, 0755, true);
		}
		foreach (scandir($src) as $name) {
			if ($name === '.' || $name === '..') {
				continue;
			}
			$from = $src . '/' . $name;
			$to = $dst . '/' . $name;
			if (is_dir($from) && !is_link($from) && is_dir($to) && !is_link($to)) {
				$this->merge($from, $to);
				@rmdir($from);
				continue;
			}
			if (is_dir($to) && !is_link($to)) {
				rename($to, $to . '.openpanel-old');
			}
			if (!rename($from, $to)) {
				throw new Exception('Could not move ' . self::show($name) . ' into ' . $dst);
			}
		}
	}

	private function editFile($path, $from, $to)
	{
		if ($from === $to || !is_file($path)) {
			return;
		}
		$data = file_get_contents($path);
		if ($data !== false && strpos($data, $from) !== false) {
			file_put_contents($path, str_replace($from, $to, $data));
			$this->log('Replaced ' . $from . ' with ' . $to . ' in ' . basename($path));
		}
	}

	// must-use plugins a managed host puts into every site: the names that give the host away, then everything to turn off
	private static $hostPlugins = array(
		'WP Engine' => array(array('wpengine-common'), array('mu-plugin.php', 'wpengine-common', 'wpe-wp-sign-on-plugin', 'wpe-wp-sign-on-plugin.php', 'wpe-cache-plugin', 'wpe-cache-plugin.php', 'wpe-elasticpress-autosuggest-logger', 'wpe-update-source-selector', 'wpe-update-source-selector.php', 'wpengine-security-auditor.php', 'slt-force-strong-passwords.php', 'force-strong-passwords', 'stop-long-comments.php')),
		'Kinsta' => array(array('kinsta-mu-plugins'), array('kinsta-mu-plugins', 'kinsta-mu-plugins.php')),
		'GoDaddy' => array(array('gd-system-plugin'), array('gd-system-plugin', 'gd-system-plugin.php')),
		'Bluehost or HostGator' => array(array('endurance-page-cache.php'), array('endurance-page-cache.php', 'endurance-browser-cache.php', 'endurance-php-edge.php')),
		'WordPress.com' => array(array('wpcomsh'), array('wpcomsh', 'wpcomsh-loader.php')),
		'Pantheon' => array(array('pantheon-mu-plugin', 'pantheon'), array('pantheon-mu-plugin', 'pantheon', 'pantheon.php')),
		'Nexcess' => array(array('nexcess-mapps'), array('nexcess-mapps', 'nexcess-mapps.php')),
		'EasyWP' => array(array('wp-nc-easywp'), array('wp-nc-easywp', 'easywp-plugin.php')),
	);

	// turns off what the old host added to the site and what only works on its servers
	private function hostLeftovers($staged, $content)
	{
		$mu = $staged . '/' . $content . '/mu-plugins';
		foreach (self::$hostPlugins as $hostName => $set) {
			$found = false;
			foreach ($set[0] as $name) {
				$found = $found || file_exists($mu . '/' . $name);
			}
			if (!$found) {
				continue;
			}
			$off = array();
			foreach ($set[1] as $name) {
				if (file_exists($mu . '/' . $name) && rename($mu . '/' . $name, $mu . '/' . $name . '.disabled-by-openpanel')) {
					$off[] = $name;
				}
			}
			// a loader that pulls in a folder that was just turned off would stop the site
			foreach ((array) glob($mu . '/*.php') as $file) {
				$code = (string) @file_get_contents($file, false, null, 0, 65536);
				foreach ($off as $name) {
					if (substr($name, -4) !== '.php' && preg_match('#[\'"/]' . preg_quote($name, '#') . '/#', $code)) {
						rename($file, $file . '.disabled-by-openpanel');
						$off[] = basename($file);
						break;
					}
				}
			}
			if ($off) {
				$this->log('Turned off ' . $hostName . '\'s own must-use plugins in ' . $content . '/mu-plugins: ' . implode(', ', $off));
				$this->note('The old host (' . $hostName . ') had its own must-use plugins in the site. They only work on its servers and were turned off: ' . implode(', ', $off) . '.');
			}
		}
		// HyperDB, a database cache or a SQLite layer: all of them are set up for the old host's database
		$db = $staged . '/' . $content . '/db.php';
		if (is_file($db)) {
			rename($db, $db . '.disabled-by-openpanel');
			$this->log('Turned off ' . $content . '/db.php, the database drop-in was set up for the old host');
			$this->note('The database drop-in (' . $content . '/db.php) was turned off because it was set up for the old host. If a plugin put it there (a database cache, HyperDB), turn that feature on again in the plugin.');
		}
	}

	// a COOKIE_DOMAIN written for the old address makes every login fail on the new one
	private function cookieDomain($file, $oldHost, $newDomain)
	{
		$data = is_file($file) ? file_get_contents($file) : false;
		if ($data === false || !preg_match('/(define\s*\(\s*[\'"]COOKIE_DOMAIN[\'"]\s*,\s*[\'"])([^\'"]*)([\'"])/i', $data, $m)) {
			return;
		}
		$bare = preg_replace('/^www\./', '', strtolower(ltrim($m[2], '.')));
		$new = preg_replace('/^www\./', '', strtolower($newDomain));
		if ($bare === '' || substr('.' . $new, -strlen($bare) - 1) === '.' . $bare) {
			return;
		}
		if (substr('.' . $oldHost, -strlen($bare) - 1) !== '.' . $bare) {
			$this->note('wp-config.php sets COOKIE_DOMAIN to ' . $m[2] . ', which is not the new address. Logging in will fail until that line is changed or removed.');
			return;
		}
		$value = ($m[2][0] === '.' ? '.' : '') . $new;
		file_put_contents($file, str_replace($m[0], $m[1] . $value . $m[3], $data));
		$this->log('Changed COOKIE_DOMAIN in wp-config.php from ' . $m[2] . ' to ' . $value);
	}

	// a WordPress older than 5.6 dies on PHP 8, so nothing that loads it can run here until one of the two changes
	private function oldCore($info)
	{
		$wp = isset($info['wp']) ? (string) $info['wp'] : '';
		if ($wp === '' || !empty($this->s['core_updated']) || PHP_MAJOR_VERSION < 8 || version_compare($wp, '5.6', '>=')) {
			return;
		}
		$php = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
		if (empty($this->s['update_core'])) {
			throw new OpmFail('WordPress ' . $wp . ' is too old for PHP ' . $php . ', which this domain runs on.', $this->diag('old_wp', array(
				'The files and the database are already copied, only the last step is left.',
				'WordPress ' . $wp . ' stops with an error on PHP 8. The old site ran PHP ' . (isset($info['php']) ? $info['php'] : 'of an older version') . '.',
				'Updating WordPress here leaves the old site as it is. Old plugins and themes may still need their own updates before they work on PHP ' . $php . '.',
				'The other way is to switch this domain to PHP 7.4 in the panel and try again.',
			), array('update', 'retry')));
		}
		$this->step('finalize', 'Updating WordPress ' . $wp . ' so it runs on PHP ' . $php);
		list($rc, $out) = $this->wp(array('core', 'download', '--force', '--skip-content'));
		if ($rc !== 0) {
			throw new OpmFail('Updating WordPress failed: ' . substr($out, 0, 300), $this->diag('old_wp', array(
				'The new WordPress files could not be downloaded from wordpress.org.',
				'Switching this domain to PHP 7.4 in the panel and trying again works without the update.',
			), array('update', 'retry')));
		}
		$this->log('Updated WordPress core from ' . $wp . ': ' . $out);
		list($rc, $out) = $this->wp(array('core', 'update-db'));
		$this->log('Database update: ' . substr($out, 0, 300));
		$this->note('WordPress was updated from ' . $wp . ' on this server because that version does not run on PHP ' . $php . '. Check plugins and the theme, the old ones may need updates too.');
		$this->s['core_updated'] = true;
		$this->save();
	}

	// a config that loads files only the old host has is rebuilt from the running site instead
	private function fetchConfig($to, $oldRoot)
	{
		$fr = $this->agent('config', array(), 'frames');
		if (!$fr || $fr[0][0] !== 'F') {
			throw new Exception('Could not read wp-config.php from the old site.');
		}
		$data = $fr[0][2];
		$foreign = array();
		if (preg_match_all('#(?:require|include)(?:_once)?\s*\(?\s*[\'"](/[^\'"]+)[\'"]#i', $data, $m)) {
			foreach ($m[1] as $p) {
				if ($oldRoot === '' || strpos($p, $oldRoot . '/') !== 0) {
					$foreign[] = $p;
				}
			}
		}
		if ($foreign) {
			$fr = $this->agent('config', array('built' => 1), 'frames');
			if ($fr && $fr[0][0] === 'F') {
				$data = $fr[0][2];
				$list = implode(', ', array_slice($foreign, 0, 3));
				$this->log('wp-config.php loads files that only exist on the old host (' . $list . '), wrote a new one from the running site\'s settings');
				$this->note('wp-config.php on the old site loads files that only exist on that host (' . $list . '), so a new one was written from the running site\'s settings. Custom lines from the old file are not in it.');
			}
		}
		if (!is_dir(dirname($to))) {
			mkdir(dirname($to), 0755, true);
		}
		file_put_contents($to, $data);
	}

	// what a single site's .htaccess has, for a network's rules that no longer fit
	private function plainHtaccess($file)
	{
		$data = is_file($file) ? (string) file_get_contents($file) : '';
		if ($data !== '' && strpos($data, 'ms-files.php') === false && !preg_match('#\[_0-9a-zA-Z-\]\+/\)\?#', $data)) {
			return;
		}
		$base = '/' . ($this->job['subdir'] !== '' ? $this->job['subdir'] . '/' : '');
		$block = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\nRewriteBase " . $base . "\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . " . $base . "index.php [L]\n</IfModule>\n# END WordPress\n";
		$new = preg_match('/# BEGIN WordPress.*?# END WordPress\n?/s', $data) ? preg_replace('/# BEGIN WordPress.*?# END WordPress\n?/s', str_replace('$', '\\$', $block), $data) : $block . $data;
		file_put_contents($file, $new);
		$this->log('Replaced the network\'s rewrite rules in .htaccess with a single site\'s');
	}

	// turns the moved network site into a normal single site: config constants, user roles, option names and network plugins
	private function msFinalize()
	{
		$ms = $this->s['ms'];
		if (!$ms) {
			return;
		}
		foreach (array('WP_ALLOW_MULTISITE', 'MULTISITE', 'SUBDOMAIN_INSTALL', 'VHOST', 'DOMAIN_CURRENT_SITE', 'PATH_CURRENT_SITE', 'SITE_ID_CURRENT_SITE', 'BLOG_ID_CURRENT_SITE', 'SUNRISE', 'NOBLOGREDIRECT', 'UPLOADBLOGSDIR') as $c) {
			$this->wp(array('config', 'delete', $c, '--type=constant', '--quiet'));
		}
		$this->plainHtaccess(rtrim($this->job['docroot'], '/') . '/.htaccess');
		$db = $this->dbConnect();
		$e = function ($s) use ($db) {
			return mysqli_real_escape_string($db, $s);
		};
		$like = function ($s) {
			return str_replace(array('\\', '_', '%'), array('\\\\', '\\_', '\\%'), $s);
		};
		$base = $ms['base'];
		$um = '`' . str_replace('`', '``', $base . 'usermeta') . '`';
		$op = '`' . str_replace('`', '``', $base . 'options') . '`';
		$us = '`' . str_replace('`', '``', $base . 'users') . '`';
		if (!$ms['main']) {
			$p = $ms['prefix'];
			$cut = strlen($p) + 1;
			// the main site's roles don't belong to this site, its own take their place; a table that was converted already has none left
			if ((int) $this->value("SELECT COUNT(*) FROM $um WHERE meta_key LIKE '" . $e($like($p)) . "%'") > 0) {
				$this->exec("DELETE FROM $um WHERE meta_key IN ('" . $e($base . 'capabilities') . "', '" . $e($base . 'user_level') . "')", 'usermeta');
				$this->exec("DELETE a FROM $um a JOIN $um b ON b.user_id = a.user_id AND b.meta_key = CONCAT('" . $e($p) . "', SUBSTRING(a.meta_key, " . (strlen($base) + 1) . ")) WHERE a.meta_key LIKE '" . $e($like($base)) . "%' AND a.meta_key NOT LIKE '" . $e($like($p)) . "%'", 'usermeta');
				$this->exec("UPDATE $um SET meta_key = CONCAT('" . $e($base) . "', SUBSTRING(meta_key, $cut)) WHERE meta_key LIKE '" . $e($like($p)) . "%'", 'usermeta');
			}
			$this->exec("DELETE a FROM $op a JOIN $op b ON b.option_name = CONCAT('" . $e($p) . "', SUBSTRING(a.option_name, " . (strlen($base) + 1) . ")) WHERE a.option_name LIKE '" . $e($like($base)) . "%' AND a.option_name NOT LIKE '" . $e($like($p)) . "%'", 'options');
			$this->exec("UPDATE $op SET option_name = CONCAT('" . $e($base) . "', SUBSTRING(option_name, $cut)) WHERE option_name LIKE '" . $e($like($p)) . "%'", 'options');
			// old networks pointed uploads at blogs.dir or a per-site folder, a single site uses wp-content/uploads
			$this->exec("UPDATE $op SET option_value = '' WHERE option_name IN ('upload_path', 'upload_url_path', 'fileupload_url') AND (option_value LIKE '%blogs.dir%' OR option_value LIKE '%/sites/%' OR option_value LIKE '%/files%')", 'options');
		}
		$this->exec("DELETE FROM $um WHERE meta_key REGEXP '^" . $e(preg_quote($base)) . "[0-9]+_(capabilities|user_level)$'", 'usermeta');
		foreach ($ms['super_admins'] as $login) {
			$uid = $this->value("SELECT ID FROM $us WHERE user_login = '" . $e((string) $login) . "'");
			if ($uid === null) {
				continue;
			}
			$uid = (int) $uid;
			$this->exec("DELETE FROM $um WHERE user_id = $uid AND meta_key IN ('" . $e($base . 'capabilities') . "', '" . $e($base . 'user_level') . "')", 'usermeta');
			$this->exec("INSERT INTO $um (user_id, meta_key, meta_value) VALUES ($uid, '" . $e($base . 'capabilities') . "', 'a:1:{s:13:\"administrator\";b:1;}'), ($uid, '" . $e($base . 'user_level') . "', '10')", 'usermeta');
		}
		// plugins the network turned on for every site have to be on for this one by itself now
		if ($ms['network_plugins']) {
			$row = $this->value("SELECT option_value FROM $op WHERE option_name = 'active_plugins'");
			$active = $row === null ? array() : @unserialize($row, array('allowed_classes' => false));
			$active = array_values(array_unique(array_merge(is_array($active) ? $active : array(), array_diff($ms['network_plugins'], array(self::BASENAME)))));
			$this->exec("UPDATE $op SET option_value = '" . $e(serialize($active)) . "' WHERE option_name = 'active_plugins'", 'options');
		}
		$n = (int) $this->value("SELECT COUNT(*) FROM $us u WHERE NOT EXISTS (SELECT 1 FROM $um m WHERE m.user_id = u.ID AND m.meta_key = '" . $e($base . 'capabilities') . "')");
		$this->log('Turned network site ' . $ms['id'] . ' into a single site');
		$this->note('This was site ' . $ms['id'] . ' of a multisite network and is a normal single site now. Super admins of the network are administrators here.' . ($n ? ' ' . $n . ' network users have no role on this site, delete them in Users if they don\'t belong.' : ''));
	}

	// the same WordPress the old site ran, for a core that came from a shared copy there or wasn't in a backup
	private function coreDownload($path, $version)
	{
		$args = array('core', 'download', '--force', '--skip-content');
		if ($version !== '' && preg_match('/^\d+\.\d+(\.\d+)?$/', $version)) {
			$args[] = '--version=' . $version;
		}
		list($rc, $out) = $this->wp($args, false, $path);
		if ($rc !== 0 && count($args) > 4) {
			array_pop($args);
			list($rc, $out) = $this->wp($args, false, $path);
		}
		if ($rc !== 0) {
			throw new OpmFail('Downloading the WordPress files failed: ' . substr($out, 0, 300), $this->diag('core', array(
				'This server could not reach wordpress.org to download WordPress.',
			), array('retry')));
		}
		$this->log('Downloaded the WordPress core files into ' . $path);
	}

	// the copy keeps quiet until visitors reach it, so the old and the new site don't both send the same mails and run the same jobs
	private function holdCron($docroot, $content)
	{
		$mu = $docroot . '/' . $content . '/mu-plugins';
		if (!is_dir($mu)) {
			@mkdir($mu, 0755, true);
		}
		$file = $mu . '/openpanel-hold-cron.php';
		$until = time() + 14 * 86400;
		$php = "<?php\n// OpenPanel: scheduled tasks wait until the domain points to this server, so the old and the new copy of the site don't both run them.\n// Delete this file to turn them on. It deletes itself on " . gmdate('Y-m-d', $until) . ".\nif (time() > " . $until . ") {\n\t@unlink(__FILE__);\n\treturn;\n}\nif (!defined('DISABLE_WP_CRON')) {\n\tdefine('DISABLE_WP_CRON', true);\n}\nif (defined('DOING_CRON') && DOING_CRON) {\n\texit;\n}\nadd_filter('action_scheduler_allow_async_request_runner', '__return_false');\n";
		if (@file_put_contents($file, $php) === false) {
			return;
		}
		$this->s['hold'] = $file;
		$this->log('Scheduled tasks (WP-Cron and Action Scheduler) wait until the domain points to this server');
	}

	// the address pairs finalize and every later sync replace in the database
	private function addressPairs($from, $to, $oldRoot, $docroot, $content)
	{
		$pairs = array();
		$ms = $this->s['ms'];
		if ($ms && !$ms['main'] && $ms['upload_url'] !== '') {
			// a network site's uploads live in a folder of their own, a single site's in wp-content/uploads
			$pairs[] = array(rtrim($ms['upload_url'], '/') . '/', $to . '/' . $content . '/uploads/');
			$net = preg_replace('#/' . preg_quote($content, '#') . '/.*$#', '', rtrim($ms['upload_url'], '/'));
			if ($net !== '' && $net !== $from && strpos($ms['upload_url'], '/' . $content . '/') !== false) {
				$pairs[] = array($net . '/' . $content . '/', $to . '/' . $content . '/');
			}
		}
		if ($to !== $from) {
			$pairs[] = array($from, $to);
		}
		foreach (isset($this->job['replace']) ? (array) $this->job['replace'] : array() as $pair) {
			if (is_array($pair) && count($pair) === 2 && strlen((string) $pair[0]) >= 4 && $pair[0] !== $pair[1]) {
				$pairs[] = array((string) $pair[0], (string) $pair[1]);
			}
		}
		$json = array();
		foreach ($pairs as $pair) {
			if (strpos($pair[0], '/') !== false) {
				$json[] = array(str_replace('/', '\\/', $pair[0]), str_replace('/', '\\/', $pair[1]));
			}
		}
		$pairs = array_merge($pairs, $json);
		// plugins keep the old server's folder in their settings (backup paths, cache folders, logs)
		if ($oldRoot !== '' && $oldRoot !== $docroot && strlen($oldRoot) > 4) {
			$pairs[] = array($oldRoot, $docroot);
		}
		return $pairs;
	}

	// what the old host or its setup leaves behind that only works there
	private function fixStaged($staged, $content, $oldRoot, $docroot, $cfgRel)
	{
		if ($oldRoot !== '') {
			foreach (array($cfgRel, '.user.ini', '.htaccess', 'php.ini', 'wordfence-waf.php', $content . '/advanced-cache.php', $content . '/wp-cache-config.php') as $rel) {
				$this->editFile($staged . '/' . $rel, $oldRoot, $docroot);
			}
		}
		// an object cache drop-in pointing at the old host's Redis or Memcached can take the whole site down
		$oc = $staged . '/' . $content . '/object-cache.php';
		if (is_file($oc)) {
			rename($oc, $oc . '.disabled-by-openpanel');
			$this->log('Turned off ' . $content . '/object-cache.php, set the object cache up again on this server if the site needs it');
			$this->note('The object cache drop-in was turned off because it pointed at the old host. Set the object cache up again here if the site used one.');
		}
		$this->hostLeftovers($staged, $content);
	}

	private function finalize()
	{
		$info = $this->s['info'];
		$docroot = rtrim($this->job['docroot'], '/');
		$this->item = null;
		$this->step('finalize', 'Setting the site up on this server');
		$staged = $this->dir . '/files';
		if (!is_dir($staged)) {
			mkdir($staged, 0755, true);
		}
		$oldRoot = rtrim(isset($info['root']) ? (string) $info['root'] : (string) $info['abspath'], '/');
		$core = isset($info['core']) ? trim((string) $info['core'], '/') : '';
		$cfgRel = !empty($info['config_rel']) && self::safeRel($info['config_rel']) ? $info['config_rel'] : 'wp-config.php';
		$content = $this->contentRel();
		if ($this->live() && !is_file($staged . '/' . $cfgRel) && !is_file($docroot . '/' . $cfgRel)) {
			$this->fetchConfig($staged . '/' . $cfgRel, $oldRoot);
		}
		$this->fixStaged($staged, $content, $oldRoot, $docroot, $cfgRel);

		$from = rtrim($info['home'], '/');
		$to = $from;
		$hp = parse_url($from);
		$host = preg_replace('/^www\./', '', strtolower(isset($hp['host']) ? $hp['host'] : ''));
		$path = isset($hp['path']) ? trim($hp['path'], '/') : '';
		if ($host !== preg_replace('/^www\./', '', $this->job['domain']) || $path !== $this->job['subdir']) {
			$to = 'https://' . $this->job['domain'] . ($this->job['subdir'] !== '' ? '/' . $this->job['subdir'] : '');
			$this->editFile($staged . '/' . $cfgRel, $from, $to);
		}
		$this->cookieDomain($staged . '/' . $cfgRel, $host, $this->job['domain']);

		$this->merge($staged, $docroot);
		$this->log('Moved the files into ' . $docroot);

		// core files the old host linked in from a shared copy, or a backup that only held wp-content
		if (!is_file($this->wpPath() . '/wp-settings.php')) {
			$this->coreDownload($this->wpPath(), isset($info['wp']) ? (string) $info['wp'] : '');
		}
		if ($core !== '' && !is_file($docroot . '/index.php')) {
			file_put_contents($docroot . '/index.php', "<?php\n// written by OpenPanel: WordPress lives in its own folder\ndefine('WP_USE_THEMES', true);\nrequire __DIR__ . '/" . addslashes($core) . "/wp-blog-header.php';\n");
			$this->log('Wrote index.php to load WordPress from ' . $core);
		}
		if (!is_file($docroot . '/' . $cfgRel) && !is_file($this->wpPath() . '/wp-config.php')) {
			$d = $this->job['db'];
			list($rc, $out) = $this->wp(array('config', 'create', '--dbname=' . $d['name'], '--dbuser=' . $d['user'], '--dbpass=' . $d['pass'], '--dbhost=' . $d['host'], '--dbprefix=' . $info['prefix'], '--skip-check', '--force'));
			if ($rc !== 0) {
				throw new Exception('Could not write wp-config.php: ' . $out);
			}
			$this->log('Wrote a new wp-config.php');
		}

		$d = $this->job['db'];
		foreach (array('DB_NAME' => $d['name'], 'DB_USER' => $d['user'], 'DB_PASSWORD' => $d['pass'], 'DB_HOST' => $d['host']) as $k => $v) {
			list($rc, $out) = $this->wp(array('config', 'set', $k, $v, '--type=constant', '--quiet'));
			if ($rc !== 0) {
				throw new Exception('Could not set ' . $k . ' in wp-config.php: ' . $out);
			}
		}
		// a backup's tables keep the prefix they had, whatever its wp-config.php says
		if (!$this->live()) {
			$this->wp(array('config', 'set', 'table_prefix', $info['prefix'], '--type=variable', '--quiet'));
		}
		$this->log('Pointed wp-config.php at the new database');
		$this->cleanOptions();
		$this->msFinalize();

		$pairs = $this->addressPairs($from, $to, $oldRoot, $docroot, $content);
		$this->s['pairs'] = $pairs;
		$this->oldCore($info);
		if ($pairs) {
			$this->step('finalize', $to !== $from ? 'Changing the site address from ' . $from . ' to ' . $to : 'Updating paths in the database');
			foreach ($pairs as $pair) {
				list($rc, $out) = $this->wp(array('search-replace', $pair[0], $pair[1], '--all-tables-with-prefix', '--skip-columns=guid', '--report-changed-only'));
				if ($rc !== 0) {
					throw new Exception('Changing the site address failed: ' . $out);
				}
				$this->log($out);
			}
			// Elementor keeps its own copy of URLs and regenerates CSS from it
			if ($to !== $from && is_dir($docroot . '/' . $content . '/plugins/elementor')) {
				list($rc, $out) = $this->wp(array('elementor', 'replace-urls', $from, $to), true);
				$this->log('Elementor: ' . ($rc === 0 ? $out : 'could not update its URLs, use Elementor > Tools > Replace URL (' . substr($out, 0, 200) . ')'));
				if ($rc !== 0) {
					$this->note('Elementor pages may still hold the old address. In wp-admin, open Elementor > Tools > Replace URL and replace ' . $from . ' with ' . $to . '.');
				}
			}
		}
		// the old host served core at the top through links, here it stays in its folder, so wp-admin moves there
		if ($core !== '' && rtrim((string) $info['siteurl'], '/') === rtrim((string) $info['home'], '/') && !file_exists($docroot . '/wp-admin')) {
			$this->wp(array('option', 'update', 'siteurl', rtrim($to, '/') . '/' . $core));
			// wp-content stays at the top, and its address would follow siteurl into the core folder otherwise
			if (strpos($content . '/', $core . '/') !== 0) {
				$this->wp(array('config', 'set', 'WP_CONTENT_URL', rtrim($to, '/') . '/' . $content, '--type=constant', '--quiet'));
			}
			$this->log('wp-admin is at ' . rtrim($to, '/') . '/' . $core . '/wp-admin now, WordPress files sit in ' . $core);
			$this->note('WordPress itself is in the ' . $core . ' folder here, so wp-admin opens at ' . rtrim($to, '/') . '/' . $core . '/wp-admin. The old host linked those files into the top folder instead.');
		}
		$this->wp(array('rewrite', 'flush'));
		$this->wp(array('cache', 'flush'));
		if ($this->live() || $this->job['source'] === 'archive') {
			$this->holdCron($docroot, $content);
		}
		$this->siteNotes($info);
		$this->s['url_from'] = $from;
		$this->s['url_to'] = $to;
		// the panel puts its own must-use plugin into this wp-content
		$this->s['content_rel'] = $this->contentRel();
		$this->s['finalized'] = true;
		$this->save();
	}

	// what the user has to know about the old host's setup before switching over
	private function siteNotes($info)
	{
		if (!empty($info['php']) && (int) $info['php'] < PHP_MAJOR_VERSION) {
			$this->note('The old site ran PHP ' . $info['php'] . ' and this domain runs PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '. Old plugins or themes may break on the newer version, check the site in Live preview and change the domain\'s PHP version if needed.');
		}
		$sec = array();
		$plugins = isset($info['plugins']) ? (array) $info['plugins'] : array();
		foreach ($plugins as $pl) {
			if (preg_match('#^(wordfence|better-wp-security|ithemes-security-pro|all-in-one-wp-security-and-firewall|sucuri-scanner|wp-cerber|limit-login-attempts-reloaded)/#', (string) $pl, $m)) {
				$sec[] = $m[1];
			}
		}
		if ($sec) {
			$this->note('The site uses a security plugin (' . implode(', ', $sec) . '). It may ask you to confirm the new server or lock a login from a new address the first time.');
		}
		$platform = isset($info['platform']) ? (string) $info['platform'] : '';
		if ($platform === 'wpcom') {
			$this->note('The site came from WordPress.com. Features that come with a WordPress.com plan stop here: paid blocks, stats history, the WordPress.com login and themes bought there (they are licensed to WordPress.com). Their settings stay in the database in case you connect Jetpack.');
		} elseif ($platform === 'pressable') {
			$this->note('The site came from Pressable. Its WordPress files were shared with other sites there, so the same WordPress version was downloaded fresh for this copy.');
		}
		$jetpack = !empty($info['jetpack']);
		foreach ($plugins as $pl) {
			$jetpack = $jetpack || strpos((string) $pl, 'jetpack/') === 0;
		}
		if ($jetpack) {
			$this->note('Jetpack is connected to the old site. When Jetpack on this copy notices the new address it asks what to do: pick Safe Mode while the old site is still live, so the two don\'t mix up stats and subscribers. After the domain points here, open Jetpack in wp-admin and move the connection over (or make a fresh one if the address changed).');
		}
		if ($this->s['hold'] !== '') {
			$this->note('Scheduled tasks (WP-Cron and Action Scheduler) are paused on this copy so the old and the new site don\'t both send the same emails or run the same jobs. They start when the domain points to this server, or when you click "Turn on scheduled tasks".');
		}
		$this->note('Not moved: email accounts, cron jobs set in the old host\'s control panel, and DNS records. Set those up here before pointing the domain at this server.');
	}

	private function removeAgent()
	{
		$this->oneShot = true;
		try {
			$this->agent('cleanup', array(), false, 30);
			$this->log('Removed the OpenPanel Migrate plugin from the old site');
			$this->oneShot = false;
			return true;
		} catch (Exception $e) {
			$this->oneShot = false;
			$this->log('Could not remove the OpenPanel Migrate plugin from the old site, delete it in wp-admin there: ' . $e->getMessage());
			return false;
		}
	}

	private static function rmTree($dir)
	{
		foreach ((array) @scandir($dir) as $name) {
			if ($name === '.' || $name === '..' || $name === '') {
				continue;
			}
			$p = $dir . '/' . $name;
			if (is_dir($p) && !is_link($p)) {
				self::rmTree($p);
			} else {
				@unlink($p);
			}
		}
		@rmdir($dir);
	}

	// what the user picked on the page after the last stop
	private function applyResume()
	{
		$r = json_decode((string) @file_get_contents($this->dir . '/resume.json'), true);
		@unlink($this->dir . '/resume.json');
		$opt = is_array($r) && isset($r['option']) ? (string) $r['option'] : '';
		if ($opt === 'slow') {
			$this->slowDown();
		}
		if ($opt === 'update') {
			$this->s['update_core'] = true;
		}
		if ($opt === 'skip' && !empty($this->s['diag']['item'])) {
			$it = $this->s['diag']['item'];
			$kind = $it['kind'] === 'table' ? 'tables' : 'files';
			if (!in_array($it['name'], $this->s['skip'][$kind], true)) {
				$this->s['skip'][$kind][] = $it['name'];
				$this->log('Skipping ' . $it['kind'] . ' ' . $it['name'] . ' as asked');
			}
		}
	}

	// a stopped run must not leave the old site showing a maintenance page
	private function stopped()
	{
		$this->ignoreCancel = true;
		if ($this->s['maint'] && $this->s['seen_agent']) {
			$this->maintenance(false);
		}
		$this->s['waiting'] = '';
	}

	// ---- later runs on a finished migration: sync the changes, then let go of the old site

	// a table's fingerprint from before and now; with no checksum (big tables) the cheaper signs have to do
	private static function sameSum($a, $b)
	{
		if (!is_array($a) || !is_array($b)) {
			return false;
		}
		if ((int) $a['rows'] !== (int) $b['rows'] || (string) $a['max'] !== (string) $b['max']) {
			return false;
		}
		if ((string) $a['sum'] !== '' && (string) $b['sum'] !== '') {
			return (string) $a['sum'] === (string) $b['sum'];
		}
		if ((string) $a['stamp'] !== '' && (string) $b['stamp'] !== '' && $a['stamp'] !== $b['stamp']) {
			return false;
		}
		return (int) $a['bytes'] === (int) $b['bytes'];
	}

	// the files that are new or changed since the last copy go into a list of their own; deleted ones are only counted
	private function diffManifest()
	{
		$was = array();
		$fh = @fopen($this->dir . '/manifest.ndjson', 'r');
		while ($fh && ($line = fgets($fh)) !== false) {
			$e = json_decode($line, true);
			if (is_array($e)) {
				$was[$e[0]] = array($e[1], (int) $e[2], isset($e[3]) ? (int) $e[3] : 0);
			}
		}
		if ($fh) {
			fclose($fh);
		}
		$f = &$this->s['files'];
		$in = fopen($this->dir . '/' . $f['manifest'], 'r');
		$out = fopen($this->dir . '/' . $f['copy'], 'w');
		$f['count'] = 0;
		$f['bytes'] = 0;
		while (($line = fgets($in)) !== false) {
			$e = json_decode($line, true);
			if (!is_array($e)) {
				continue;
			}
			$old = isset($was[$e[0]]) ? $was[$e[0]] : null;
			unset($was[$e[0]]);
			if ($e[1] === 'd') {
				if ($old === null) {
					fwrite($out, $line);
				}
				continue;
			}
			$mtime = isset($e[3]) ? (int) $e[3] : 0;
			if ($old === null || $old[1] !== (int) $e[2] || ($old[2] && $mtime && $old[2] !== $mtime)) {
				fwrite($out, $line);
				$f['count']++;
				$f['bytes'] += (int) $e[2];
			}
		}
		fclose($in);
		fclose($out);
		$gone = 0;
		foreach ($was as $w) {
			$gone += $w[0] === 'f' ? 1 : 0;
		}
		$this->s['sync']['gone'] = $gone;
		$this->log($f['count'] . ' files are new or changed on the old site' . ($gone ? ', ' . $gone . ' were deleted there and stay here' : ''));
	}

	// the options rows that only matter while the plugin runs on the old site
	private function cleanOptions()
	{
		$db = $this->dbConnect();
		$opts = '`' . str_replace('`', '``', $this->s['info']['prefix'] . 'options') . '`';
		$res = mysqli_query($db, 'SELECT option_value FROM ' . $opts . " WHERE option_name = 'active_plugins'");
		$row = $res ? mysqli_fetch_row($res) : null;
		if ($row) {
			$active = @unserialize($row[0], array('allowed_classes' => false));
			if (is_array($active) && in_array(self::BASENAME, $active, true)) {
				$active = array_values(array_diff($active, array(self::BASENAME)));
				mysqli_query($db, 'UPDATE ' . $opts . " SET option_value = '" . mysqli_real_escape_string($db, serialize($active)) . "' WHERE option_name = 'active_plugins'");
			}
		}
		mysqli_query($db, 'DELETE FROM ' . $opts . " WHERE option_name = 'opm_maintenance_until'");
	}

	// copies what changed on the old site since the copy: tables whose fingerprint moved, files that are new or newer
	private function sync()
	{
		$sy = &$this->s['sync'];
		// the old site's maintenance page during the sync is its own choice, not the first run's
		$this->job['maintenance'] = !empty($sy['maint']);
		if ($sy['phase'] === 'start') {
			$this->s['agent_ok'] = false;
			$sy['phase'] = 'tables';
		}
		$this->connect();
		if ($sy['phase'] === 'tables') {
			$this->step('sync', 'Looking for changes on the old site');
			$t = $this->agent('tables');
			$tables = $this->s['ms'] ? $this->msTables($t['tables']) : $t['tables'];
			$names = array();
			foreach ($tables as $tt) {
				if (empty($tt['view']) && !in_array($tt['name'], $this->s['skip']['tables'], true)) {
					$names[] = $tt['name'];
				}
			}
			$now = array();
			while ($left = array_values(array_diff($names, array_keys($now)))) {
				$r = $this->agent('sums', array('tables' => $left));
				$got = isset($r['sums']) ? (array) $r['sums'] : array();
				if (!$got) {
					throw new OpmFail('The old site did not say which tables changed.', $this->diag('limit', array('PHP on the old host can\'t read the tables within its limits.'), array('retry', 'slow')));
				}
				$now = array_merge($now, $got);
				$this->checkCancel();
			}
			$changed = array();
			$names = array();
			foreach ($tables as $tt) {
				if (isset($now[$tt['name']]) && !self::sameSum(isset($this->s['db']['sums'][$tt['name']]) ? $this->s['db']['sums'][$tt['name']] : null, $now[$tt['name']])) {
					$changed[] = $tt;
					$names[] = $tt['name'];
				}
			}
			$this->s['db'] = array_merge($this->s['db'], array('tables' => $changed, 'i' => 0, 'created' => false, 'cursor' => null, 'done' => false, 'pass' => 0, 'trows' => 0, 'changed' => array(), 'shadow' => true, 'rows' => 0, 'pending' => array(), 'pending_sums' => array()));
			$this->log($changed ? 'Changed on the old site: ' . implode(', ', $names) : 'No table changed on the old site');
			$sy['phase'] = 'db';
			$this->save();
		}
		if ($sy['phase'] === 'db') {
			$this->database();
			// the old site's file list is compared with the one from the last copy
			$this->s['files'] = array_merge($this->s['files'], array('listed' => false, 'cursor' => '', 'msize' => 0, 'count' => 0, 'bytes' => 0, 'links' => 0, 'core_links' => 0, 'unreadable' => 0, 'nested' => array(), 'moff' => 0, 'done_count' => 0, 'done_bytes' => 0, 'part' => '', 'missing' => 0, 'done' => false, 'manifest' => 'manifest-new.ndjson', 'copy' => 'manifest-sync.ndjson'));
			@unlink($this->dir . '/manifest-new.ndjson');
			self::rmTree($this->dir . '/files');
			$sy['phase'] = 'list';
			$this->save();
		}
		if ($sy['phase'] === 'list') {
			$this->listFiles();
			$this->diffManifest();
			$sy['phase'] = 'files';
			$this->save();
		}
		if ($sy['phase'] === 'files') {
			$this->files();
			$sy['phase'] = 'apply';
			$this->save();
		}
		if ($sy['phase'] === 'apply') {
			$this->step('sync', 'Putting the changes in place');
			$info = $this->s['info'];
			$docroot = rtrim($this->job['docroot'], '/');
			$staged = $this->dir . '/files';
			$oldRoot = rtrim(isset($info['root']) ? (string) $info['root'] : (string) $info['abspath'], '/');
			$cfgRel = !empty($info['config_rel']) && self::safeRel($info['config_rel']) ? $info['config_rel'] : 'wp-config.php';
			$this->swapAll();
			if (is_dir($staged)) {
				$this->fixStaged($staged, $this->contentRel(), $oldRoot, $docroot, $cfgRel);
				$this->merge($staged, $docroot);
				self::rmTree($staged);
			}
			@rename($this->dir . '/manifest-new.ndjson', $this->dir . '/manifest.ndjson');
			@unlink($this->dir . '/manifest-sync.ndjson');
			$this->s['files']['manifest'] = 'manifest.ndjson';
			$this->s['files']['copy'] = 'manifest.ndjson';
			$synced = $sy['tables'];
			if (in_array($info['prefix'] . 'options', $synced, true)) {
				$this->cleanOptions();
			}
			if ($this->s['ms'] && (in_array($info['prefix'] . 'options', $synced, true) || in_array($info['prefix'] . 'usermeta', $synced, true))) {
				$this->msFinalize();
			}
			$this->wp(array('rewrite', 'flush'));
			$this->wp(array('cache', 'flush'));
			if ($this->s['maint']) {
				$this->maintenance(false);
			}
			$sy['files'] = (int) $this->s['files']['done_count'];
			$sy['last'] = time();
			$sy['phase'] = 'done';
			$this->log('Sync done: ' . count($synced) . ' tables and ' . $sy['files'] . ' files copied again');
		}
	}

	// a stopped sync leaves the site as it was: side tables and half-copied files go
	private function dropSync()
	{
		$db = $this->dbConnect();
		$res = mysqli_query($db, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '" . mysqli_real_escape_string($db, str_replace('_', '\\_', $this->s['info']['prefix'])) . "opmsync\\_%'");
		while ($res && ($r = mysqli_fetch_row($res))) {
			$this->q('DROP TABLE IF EXISTS `' . str_replace('`', '``', $r[0]) . '`');
		}
		self::rmTree($this->dir . '/files');
		@unlink($this->dir . '/manifest-new.ndjson');
		@unlink($this->dir . '/manifest-sync.ndjson');
		$this->s['files']['manifest'] = 'manifest.ndjson';
		$this->s['files']['copy'] = 'manifest.ndjson';
		$this->s['db']['shadow'] = false;
		$this->s['db']['pending'] = array();
		$this->s['db']['pending_sums'] = array();
		$this->s['sync']['phase'] = 'done';
	}

	private function releaseHold()
	{
		if ($this->s['hold'] !== '' && is_file($this->s['hold'])) {
			@unlink($this->s['hold']);
			$this->log('Scheduled tasks are on');
		}
		$this->s['hold'] = '';
	}

	// the user is done with the old site: the plugin leaves it, and scheduled tasks start here when asked to
	private function finish($req)
	{
		$this->ignoreCancel = true;
		if ($this->s['seen_agent'] && $this->s['agent_removed'] !== true) {
			if ($this->s['maint']) {
				$this->maintenance(false);
			}
			$this->s['agent_removed'] = $this->removeAgent();
		}
		$this->s['agent_kept'] = false;
		if (!empty($req['release'])) {
			$this->releaseHold();
		}
		foreach (array('agent.zip', 'auth') as $name) {
			@unlink($this->dir . '/' . $name);
		}
	}

	// ---- a file instead of a live site

	// the export or backup file: one in the account, or one downloaded from a link first
	private function sourceFile()
	{
		if (!empty($this->job['file'])) {
			$p = (string) $this->job['file'];
			if (!is_file($p) && !is_dir($p)) {
				throw new OpmFail($p . ' is no longer there.', $this->diag('file', array('Upload the file again with the File Manager or FTP, then try again.'), array('retry')));
			}
			return $p;
		}
		$url = (string) $this->job['file_url'];
		$name = preg_replace('/[^A-Za-z0-9._-]/', '_', basename((string) parse_url($url, PHP_URL_PATH)));
		$to = $this->dir . '/download/' . ($name === '' || $name[0] === '.' ? 'download' : $name);
		if (!empty($this->s['imp']['downloaded'])) {
			return $to;
		}
		if (!is_dir(dirname($to))) {
			mkdir(dirname($to), 0700, true);
		}
		$shown = (string) $this->job['source_url'];
		$this->step('connect', 'Downloading ' . $shown);
		$self = $this;
		for ($try = 0; ; $try++) {
			clearstatcache();
			$have = is_file($to) ? filesize($to) : 0;
			$fh = fopen($to, 'ab');
			$ch = curl_init($url);
			$opts = array(
				CURLOPT_FILE => $fh, CURLOPT_FAILONERROR => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 10, CURLOPT_CONNECTTIMEOUT => 30, CURLOPT_LOW_SPEED_LIMIT => 1024, CURLOPT_LOW_SPEED_TIME => 120,
				CURLOPT_USERAGENT => self::$agents[0], CURLOPT_NOPROGRESS => false,
				CURLOPT_PROGRESSFUNCTION => function ($c, $total, $now) use ($self, $have) {
					$self->s['message'] = 'Downloading the file (' . round(($have + $now) / 1048576) . ($total > 0 ? ' of ' . round(($have + $total) / 1048576) : '') . ' MB)';
					return $self->tick();
				},
			);
			if (defined('CURLOPT_PROTOCOLS')) {
				$opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
				$opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
			}
			if ($have > 0) {
				$opts[CURLOPT_RANGE] = $have . '-';
			}
			curl_setopt_array($ch, $opts);
			$ok = curl_exec($ch);
			$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$err = curl_error($ch);
			curl_close($ch);
			fclose($fh);
			$this->checkCancel();
			if ($ok && $have > 0 && $code === 200) {
				// the server ignored the range and sent it all again
				$data = fopen($to, 'r+');
				ftruncate($data, 0);
				fclose($data);
				continue;
			}
			if ($ok && ($code === 200 || $code === 206 || ($code === 416 && $have > 0))) {
				break;
			}
			if ($code >= 400 || $try >= 5) {
				throw new OpmFail('Downloading ' . $shown . ' failed: ' . ($code ? 'HTTP ' . $code : $err), $this->diag('file', array(
					'The link expired or needs a login. Links from backup plugins and WordPress.com work for a limited time, make a new one.',
					'Upload the file with the File Manager or FTP instead and pick it from there.',
				), array('retry')));
			}
			$this->wait(min(60, 5 * ($try + 1)), 'The download broke off (' . $err . '), going on in a moment');
		}
		$this->s['imp']['downloaded'] = true;
		$this->save();
		return $to;
	}

	// a shell command that may take a while, with the heartbeat going
	private function sh($cmd)
	{
		$proc = proc_open($cmd . ' 2>&1', array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w')), $pipes);
		if (!is_resource($proc)) {
			return array(1, 'could not start ' . $cmd);
		}
		stream_set_blocking($pipes[1], false);
		$out = '';
		while (true) {
			$r = array($pipes[1]);
			$w = null;
			$x = null;
			if (@stream_select($r, $w, $x, 5) > 0) {
				$chunk = fread($pipes[1], 65536);
				if ($chunk === false || ($chunk === '' && feof($pipes[1]))) {
					break;
				}
				$out = substr($out . $chunk, -65536);
			} elseif (feof($pipes[1])) {
				break;
			}
			if ($this->cancelled()) {
				proc_terminate($proc);
			}
			$this->beat();
		}
		fclose($pipes[1]);
		$rc = proc_close($proc);
		$this->checkCancel();
		return array($rc, trim($out));
	}

	private static function magic($file)
	{
		$fh = @fopen($file, 'rb');
		if (!$fh) {
			return '';
		}
		$head = (string) fread($fh, 512);
		fclose($fh);
		if (strncmp($head, "PK\x03\x04", 4) === 0) {
			return 'zip';
		}
		if (strncmp($head, "\x1f\x8b", 2) === 0) {
			return 'gz';
		}
		if (substr($head, 257, 5) === 'ustar') {
			return 'tar';
		}
		if (preg_match('/^\s*<\?xml|<rss/i', $head)) {
			return 'xml';
		}
		return '';
	}

	// one or more files: a folder holds all the parts of a backup (UpdraftPlus makes several)
	private static function parts($src)
	{
		if (!is_dir($src)) {
			return array($src);
		}
		$out = array();
		foreach ((array) scandir($src) as $n) {
			if ($n !== '.' && $n !== '..' && is_file($src . '/' . $n)) {
				$out[] = $src . '/' . $n;
			}
		}
		sort($out);
		return $out;
	}

	// the WordPress export files to import: an .xml, a .zip of them (WordPress.com) or a .gz
	private function wxrFiles($src)
	{
		$out = array();
		$dir = $this->dir . '/wxr';
		foreach (self::parts($src) as $p) {
			$kind = self::magic($p);
			if ($kind === 'xml') {
				$out[] = $p;
			} elseif ($kind === 'zip' || $kind === 'gz') {
				@mkdir($dir, 0700, true);
				list($rc, $msg) = $kind === 'zip' ? $this->sh('unzip -qq -o ' . escapeshellarg($p) . ' -d ' . escapeshellarg($dir)) : $this->sh('gunzip -c ' . escapeshellarg($p) . ' > ' . escapeshellarg($dir . '/' . basename($p, '.gz') . '.xml'));
				if ($rc !== 0) {
					throw new OpmFail('Could not unpack ' . basename($p) . ': ' . $msg, $this->diag('file', array('The file is damaged or not complete. Download it again from the old site.'), array('retry')));
				}
			}
		}
		$it = is_dir($dir) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) : array();
		foreach ($it as $f) {
			if (preg_match('/\.xml$/i', $f->getFilename()) && self::magic($f->getPathname()) === 'xml') {
				$out[] = $f->getPathname();
			}
		}
		sort($out);
		$good = array();
		foreach ($out as $p) {
			$head = (string) file_get_contents($p, false, null, 0, 65536);
			if (strpos($head, 'wordpress.org/export/') !== false) {
				$good[] = $p;
			}
		}
		if (!$good) {
			throw new OpmFail('No WordPress export file was found in ' . basename($src) . '.', $this->diag('file', array(
				'Pick the file from Tools > Export in the old site\'s wp-admin ("All content"). On WordPress.com it comes as a .zip by email or as a download link.',
				'For a full backup made by a plugin, pick "Backup file" as the source instead.',
			), array()));
		}
		return $good;
	}

	private static function wxrMeta($file)
	{
		$head = (string) file_get_contents($file, false, null, 0, 65536);
		$meta = array('title' => 'WordPress', 'home' => '');
		if (preg_match('#<title>(.*?)</title>#s', $head, $m)) {
			$meta['title'] = trim(html_entity_decode(preg_replace('/^<!\[CDATA\[|\]\]>$/', '', trim($m[1])), ENT_QUOTES, 'UTF-8'));
		}
		if (preg_match('#<wp:base_blog_url>\s*(https?://[^<\s]+)\s*</wp:base_blog_url>#', $head, $m) || preg_match('#<link>\s*(https?://[^<\s]+)\s*</link>#', $head, $m)) {
			$meta['home'] = rtrim($m[1], '/');
		}
		return $meta;
	}

	// a fresh WordPress filled from export files with the WordPress importer, which also fetches the media
	private function wxr()
	{
		if (!$this->s['imp']) {
			$this->s['imp'] = array('phase' => 'fetch', 'files' => array(), 'i' => 0, 'failed' => 0);
		}
		$imp = &$this->s['imp'];
		// built in the job folder and moved over at the end, so a cancel leaves the domain's folder untouched
		$docroot = $this->dir . '/site';
		$to = 'https://' . $this->job['domain'] . ($this->job['subdir'] !== '' ? '/' . $this->job['subdir'] : '');
		if ($imp['phase'] === 'fetch') {
			$this->step('connect', 'Reading the export file');
			$imp['files'] = $this->wxrFiles($this->sourceFile());
			$meta = self::wxrMeta($imp['files'][0]);
			$imp['title'] = $meta['title'];
			$this->s['info'] = array('wp' => '', 'php' => '', 'home' => $meta['home'], 'siteurl' => $meta['home'], 'abspath' => '', 'root' => '', 'core' => '', 'content_dir' => '', 'prefix' => 'wp_', 'admin_email' => (string) $this->job['admin_email'], 'plugins' => array());
			$this->log('Export of ' . ($meta['home'] !== '' ? $meta['home'] : 'a site') . ' in ' . count($imp['files']) . ' file' . (count($imp['files']) > 1 ? 's' : ''));
			$imp['phase'] = 'install';
			$this->save();
		}
		if ($imp['phase'] === 'install') {
			$this->step('database', 'Installing WordPress');
			if (!is_dir($docroot)) {
				mkdir($docroot, 0755, true);
			}
			if (!is_file($docroot . '/wp-settings.php')) {
				list($rc, $out) = $this->wp(array('core', 'download', '--force'), false, $docroot);
				if ($rc !== 0) {
					throw new OpmFail('Downloading WordPress failed: ' . substr($out, 0, 300), $this->diag('core', array('This server could not reach wordpress.org, or wp-cli stopped with the error above.'), array('retry')));
				}
			}
			$d = $this->job['db'];
			if (!is_file($docroot . '/wp-config.php')) {
				list($rc, $out) = $this->wp(array('config', 'create', '--dbname=' . $d['name'], '--dbuser=' . $d['user'], '--dbpass=' . $d['pass'], '--dbhost=' . $d['host'], '--dbprefix=wp_', '--skip-check'), false, $docroot);
				if ($rc !== 0) {
					throw new Exception('Could not write wp-config.php: ' . $out);
				}
			}
			$pass = (string) @file_get_contents($this->dir . '/secret');
			list($rc) = $this->wp(array('core', 'is-installed'), false, $docroot);
			if ($rc !== 0) {
				if ($pass === '') {
					throw new OpmFail('The password for the new site\'s admin is no longer stored.', $this->diag('error', array('Cancel and start again.'), array()));
				}
				list($rc, $out) = $this->wp(array('core', 'install', '--url=' . $to, '--title=' . $imp['title'], '--admin_user=' . $this->job['admin_user'], '--admin_password=' . $pass, '--admin_email=' . $this->job['admin_email'], '--skip-email'), false, $docroot);
				if ($rc !== 0) {
					throw new Exception('Installing WordPress failed: ' . $out);
				}
			}
			@unlink($this->dir . '/secret');
			list(, $ver) = $this->wp(array('core', 'version'), false, $docroot);
			$this->s['info']['wp'] = trim($ver);
			$imp['phase'] = 'importer';
			$this->save();
		}
		if ($imp['phase'] === 'importer') {
			list($rc, $out) = $this->wp(array('plugin', 'install', 'wordpress-importer', '--activate'), false, $docroot);
			if ($rc !== 0) {
				throw new OpmFail('Installing the WordPress importer failed: ' . substr($out, 0, 300), $this->diag('core', array('This server could not reach wordpress.org, or wp-cli stopped with the error above.'), array('retry')));
			}
			$imp['phase'] = 'import';
			$this->save();
		}
		if ($imp['phase'] === 'import') {
			while ($imp['i'] < count($imp['files'])) {
				$this->step('files', 'Importing posts, pages and media' . (count($imp['files']) > 1 ? ' (file ' . ($imp['i'] + 1) . ' of ' . count($imp['files']) . ')' : ''));
				list($rc, $out) = $this->wp(array('import', $imp['files'][$imp['i']], '--authors=create'), true, $docroot, true);
				$failed = preg_match_all('/^.*(Failed to import|Remote server (returned|did not)|Invalid file type).*$/mi', $out, $m);
				$imp['failed'] += $failed;
				foreach (array_slice($m[0], 0, 20) as $line) {
					$this->log(trim($line));
				}
				if ($rc !== 0) {
					throw new OpmFail('Importing ' . basename($imp['files'][$imp['i']]) . ' failed: ' . substr($out, -300), $this->diag('import', array('The export file is damaged or not complete.'), array('retry')));
				}
				$imp['i']++;
				$this->save();
			}
			$imp['phase'] = 'finish';
		}
		$this->step('finalize', 'Setting the site up');
		$from = (string) $this->s['info']['home'];
		$this->s['pairs'] = array();
		if ($from !== '' && $from !== $to) {
			$this->s['pairs'] = array(array($from, $to), array(str_replace('/', '\\/', $from), str_replace('/', '\\/', $to)));
			foreach ($this->s['pairs'] as $pair) {
				list(, $out) = $this->wp(array('search-replace', $pair[0], $pair[1], '--all-tables-with-prefix', '--skip-columns=guid', '--report-changed-only'), false, $docroot);
				$this->log($out);
			}
		}
		$this->wp(array('plugin', 'deactivate', 'wordpress-importer'), false, $docroot);
		$this->wp(array('rewrite', 'structure', '/%postname%/'), false, $docroot);
		$this->wp(array('rewrite', 'flush'), false, $docroot);
		if (is_dir($docroot)) {
			$real = rtrim($this->job['docroot'], '/');
			$this->merge($docroot, $real);
			self::rmTree($docroot);
			$this->plainHtaccess($real . '/.htaccess');
			$this->log('Moved the site into ' . $real);
		}
		if ($imp['failed']) {
			$this->note($imp['failed'] . ' items (mostly images) could not be fetched from the old site. The log lists them; on a private or deleted site they are no longer reachable, add them by hand from the media export.');
		}
		$this->note('Imported from an export file: posts, pages, comments, categories, tags, menus and media. The theme, plugins, widgets and settings are not part of an export, set those up again here.');
		$this->note('Log in to the new site with the admin account you entered. Authors from the export were added as users without a password, they can use "Lost your password". An author with the same email as that admin can\'t be added again, so their posts belong to the admin now.');
		$this->s['url_from'] = $from;
		$this->s['url_to'] = $to;
		$this->s['finalized'] = true;
	}

	// streams an All-in-One WP Migration .wpress file apart: a 4377-byte header per file, then its bytes
	private function wpress($file, $to)
	{
		$fh = fopen($file, 'rb');
		if (!$fh) {
			throw new Exception('Could not open ' . $file);
		}
		$n = 0;
		while (!feof($fh)) {
			$head = fread($fh, 4377);
			if ($head === false || strlen($head) < 4377 || trim($head, "\0") === '') {
				break;
			}
			// each field ends at its first NUL; newer versions put a checksum at the end of the path field
			$field = function ($at, $len) use ($head) {
				$v = substr($head, $at, $len);
				$z = strpos($v, "\0");
				return $z === false ? $v : substr($v, 0, $z);
			};
			$name = $field(0, 255);
			$size = (int) $field(255, 14);
			$path = trim($field(281, 4096), '/');
			$rel = ($path === '' || $path === '.' ? '' : $path . '/') . $name;
			$out = null;
			if (self::safeRel($rel)) {
				if (!is_dir(dirname($to . '/' . $rel))) {
					@mkdir(dirname($to . '/' . $rel), 0755, true);
				}
				$out = @fopen($to . '/' . $rel, 'wb');
			}
			$left = $size;
			while ($left > 0) {
				$data = fread($fh, min(1048576, $left));
				if ($data === false || $data === '') {
					break;
				}
				if ($out) {
					fwrite($out, $data);
				}
				$left -= strlen($data);
			}
			if ($out) {
				fclose($out);
			}
			if (++$n % 200 === 0) {
				$this->checkCancel();
			}
		}
		fclose($fh);
		return $n;
	}

	// unpacks one part of a backup into the work folder, files that belong in wp-content go there
	private function unpackPart($p, $to)
	{
		$name = basename($p);
		$kind = self::magic($p);
		$content = $to . '/wp-content';
		$this->log('Unpacking ' . $name);
		if (preg_match('/\.wpress$/i', $name)) {
			@mkdir($content, 0755, true);
			$n = $this->wpress($p, $content);
			foreach (array('database.sql', 'package.json') as $f) {
				if (is_file($content . '/' . $f)) {
					rename($content . '/' . $f, $to . '/' . $f);
				}
			}
			$this->s['imp']['ai1wm'] = true;
			return $this->log('Unpacked ' . $n . ' entries from ' . $name);
		}
		// UpdraftPlus splits wp-content into parts without the wp-content folder in their paths
		$updraft = preg_match('/^backup_.*-(plugins|themes|uploads|others|mu-plugins)\d*\.(zip|tar|tar\.gz)$/i', $name);
		if ($kind === 'zip') {
			$dest = $updraft ? $content : $to;
			@mkdir($dest, 0755, true);
			list($rc, $out) = $this->sh('unzip -qq -o ' . escapeshellarg($p) . ' -d ' . escapeshellarg($dest));
		} elseif ($kind === 'tar' || ($kind === 'gz' && preg_match('/\.(tar\.gz|tgz)$/i', $name))) {
			$dest = $updraft ? $content : $to;
			@mkdir($dest, 0755, true);
			list($rc, $out) = $this->sh('tar -x' . ($kind === 'gz' ? 'z' : '') . 'f ' . escapeshellarg($p) . ' --no-same-owner -C ' . escapeshellarg($dest));
		} elseif ($kind === 'gz') {
			@mkdir($to . '/sql', 0755, true);
			list($rc, $out) = $this->sh('gunzip -c ' . escapeshellarg($p) . ' > ' . escapeshellarg($to . '/sql/' . preg_replace('/\.gz$/i', '', $name) . (preg_match('/\.sql\.gz$/i', $name) ? '' : '.sql')));
		} elseif (preg_match('/\.sql$/i', $name)) {
			@mkdir($to . '/sql', 0755, true);
			$rc = copy($p, $to . '/sql/' . $name) ? 0 : 1;
			$out = 'copy failed';
		} else {
			$this->log('Skipping ' . $name . ', not an archive or a database dump');
			return;
		}
		// unzip says 1 for warnings, such as names it had to fix
		if ($rc !== 0 && !($kind === 'zip' && $rc === 1)) {
			throw new OpmFail('Could not unpack ' . $name . ': ' . substr($out, 0, 300), $this->diag('file', array(
				'The file is damaged or not complete. Download it again.',
				'This account ran out of disk space while unpacking.',
			), array('retry')));
		}
	}

	// the shallowest folder with wp-content in it is the site
	private static function findRoot($top)
	{
		$level = array($top);
		for ($depth = 0; $depth <= 5 && $level; $depth++) {
			$next = array();
			foreach ($level as $dir) {
				if (is_dir($dir . '/wp-content') && !is_link($dir . '/wp-content')) {
					return $dir;
				}
				foreach ((array) @scandir($dir) as $n) {
					if ($n !== '.' && $n !== '..' && $n !== '' && is_dir($dir . '/' . $n) && !is_link($dir . '/' . $n)) {
						$next[] = $dir . '/' . $n;
					}
				}
			}
			sort($next);
			$level = $next;
		}
		return '';
	}

	// database dumps in the backup, never ones that sit in a plugin or upload folder
	private static function findSql($dir, &$out, $depth = 0)
	{
		foreach ((array) @scandir($dir) as $n) {
			if ($n === '.' || $n === '..' || $n === 'wp-content' || is_link($dir . '/' . $n)) {
				continue;
			}
			$p = $dir . '/' . $n;
			if (is_dir($p) && $depth < 4) {
				self::findSql($p, $out, $depth + 1);
			} elseif (is_file($p) && preg_match('/\.sql$/i', $n)) {
				$out[] = $p;
			}
		}
	}

	// the dump that belongs to this site: named after its database, or the biggest set in one folder
	private function pickSql($unpack, $root)
	{
		$all = array();
		self::findSql($unpack, $all);
		if (!$all) {
			return array();
		}
		$dbName = '';
		$cfg = $root !== '' && is_file($root . '/wp-config.php') ? (string) file_get_contents($root . '/wp-config.php') : '';
		if (preg_match('/define\s*\(\s*[\'"]DB_NAME[\'"]\s*,\s*[\'"]([^\'"]+)/', $cfg, $m)) {
			$dbName = $m[1];
		}
		$named = array();
		foreach ($all as $p) {
			if ($dbName !== '' && stripos(basename($p), $dbName) !== false) {
				$named[] = $p;
			}
		}
		if ($named) {
			return $named;
		}
		$groups = array();
		foreach ($all as $p) {
			$groups[dirname($p)][] = $p;
		}
		$best = array();
		$bestSize = -1;
		foreach ($groups as $g) {
			$size = 0;
			foreach ($g as $p) {
				$size += filesize($p);
			}
			if ($size > $bestSize) {
				$best = $g;
				$bestSize = $size;
			}
		}
		sort($best);
		return $best;
	}

	// runs a SQL dump statement by statement from a byte offset, so a stop carries on where it was
	private function importSql($file, &$off, $ai1wm)
	{
		$fh = fopen($file, 'rb');
		$total = filesize($file);
		fseek($fh, $off);
		$buf = '';
		$pos = 0;
		$quote = '';
		$start = $off;
		$lastSave = 0;
		while (true) {
			if ($pos >= strlen($buf) - 4 && !feof($fh)) {
				$buf = substr($buf, 0) . fread($fh, 1048576);
			}
			if ($pos >= strlen($buf)) {
				break;
			}
			$skip = $quote !== '' ? strcspn($buf, $quote . '\\', $pos) : strcspn($buf, "'\"`;-#", $pos);
			if ($skip > 0) {
				$pos += $skip;
				continue;
			}
			$c = $buf[$pos];
			if ($quote !== '') {
				if ($c === '\\' && $quote !== '`') {
					$pos += 2;
					continue;
				}
				if ($c === $quote) {
					$quote = '';
				}
				$pos++;
				continue;
			}
			if ($c === '\'' || $c === '"' || $c === '`') {
				$quote = $c;
				$pos++;
				continue;
			}
			// a comment line between statements
			// "--" is a comment when whitespace follows, mysqldump writes bare "--" lines too
			if (($c === '-' && substr($buf, $pos, 2) === '--' && ($pos + 2 >= strlen($buf) || strpos(" \t\r\n", $buf[$pos + 2]) !== false)) || $c === '#') {
				if (strspn($buf, " \t\r\n") >= $pos) {
					$nl = strpos($buf, "\n", $pos);
					while ($nl === false && !feof($fh)) {
						$buf .= fread($fh, 1048576);
						$nl = strpos($buf, "\n", $pos);
					}
					$cut = $nl === false ? strlen($buf) : $nl + 1;
					$start += $cut;
					$buf = (string) substr($buf, $cut);
					$pos = 0;
					continue;
				}
			}
			if ($c === ';') {
				$stmt = trim(substr($buf, 0, $pos));
				$start += $pos + 1;
				$buf = (string) substr($buf, $pos + 1);
				$pos = 0;
				$this->runDump($stmt, $ai1wm);
				$off = $start;
				if (time() - $lastSave >= 5) {
					$lastSave = time();
					$this->s['message'] = 'Importing the database (' . round($off / 1048576) . ' of ' . round($total / 1048576) . ' MB)';
					$this->checkCancel();
					$this->save();
				}
				continue;
			}
			$pos++;
		}
		$rest = trim($buf);
		if ($rest !== '') {
			$this->runDump($rest, $ai1wm);
		}
		$off = $total;
		fclose($fh);
	}

	private function runDump($stmt, $ai1wm)
	{
		// mysqldump puts "-- Table structure" lines and plain comments in front of statements, they'd hide what the statement is
		$stmt = trim($stmt);
		while (preg_match('#^(--[^\n]*(\n|$)|\#[^\n]*(\n|$)|/\*(?!!).*?\*/)\s*#s', $stmt, $m)) {
			$stmt = (string) substr($stmt, strlen($m[0]));
		}
		if ($stmt === '') {
			return;
		}
		if ($ai1wm) {
			$stmt = str_replace('SERVMASK_PREFIX_', 'wp_', $stmt);
		}
		// the dump's own database, users and stored code aren't this site's to make
		if (preg_match('/^(CREATE\s+DATABASE|USE\s|DELIMITER|LOCK\s+TABLES|UNLOCK\s+TABLES|CREATE\s+(DEFINER|TRIGGER|PROCEDURE|FUNCTION|EVENT)|\/\*!\d+\s+CREATE\s+(\S+\s+)*(TRIGGER|PROCEDURE|FUNCTION|EVENT))/i', $stmt)) {
			return;
		}
		if (preg_match('/^CREATE\s+TABLE\s+(IF\s+NOT\s+EXISTS\s+)?`?([^`\s(]+)`?/i', $stmt, $m)) {
			$this->createTable($m[2], $stmt);
			return;
		}
		if (preg_match('/^CREATE\s+(OR\s+REPLACE\s+)?(ALGORITHM|SQL|VIEW|DEFINER)/i', $stmt) || preg_match('/^\/\*!\d+\s+(CREATE|VIEW)/i', $stmt)) {
			if ($this->q(preg_replace('/DEFINER\s*=\s*\S+\s*/i', '', $stmt))) {
				$this->log('Skipped a view the dump creates: ' . substr($stmt, 0, 120));
			}
			return;
		}
		$this->exec($stmt, 'the database dump');
	}

	// a backup file from a plugin, WordPress.com or a control panel, put up the same way a live copy is
	private function archive()
	{
		if (!$this->s['imp']) {
			$this->s['imp'] = array('phase' => 'fetch', 'parts' => array(), 'i' => 0, 'sql' => array(), 'sql_i' => 0, 'sql_off' => 0);
		}
		$imp = &$this->s['imp'];
		$unpack = $this->dir . '/unpack';
		if ($imp['phase'] === 'fetch') {
			$this->step('connect', 'Reading the backup file');
			$imp['parts'] = self::parts($this->sourceFile());
			$imp['phase'] = 'unpack';
			self::rmTree($unpack);
			$this->save();
		}
		if ($imp['phase'] === 'unpack') {
			$this->step('files', 'Unpacking the backup');
			$need = 0;
			foreach ($imp['parts'] as $p) {
				$need += (int) @filesize($p);
			}
			$free = @disk_free_space($this->dir);
			$quota = isset($this->job['quota_free']) ? (float) $this->job['quota_free'] : -1;
			$room = $quota >= 0 && ($free === false || $quota < $free) ? $quota : $free;
			if ($room !== false && $need * 2.2 > $room) {
				throw new OpmFail('The backup needs about ' . round($need * 2.2 / 1048576) . ' MB to unpack and import, and this account has ' . round($room / 1048576) . ' MB free.', $this->diag('disk', array('Free up space or move to a bigger plan, then try again.'), array('retry')));
			}
			@mkdir($unpack, 0700, true);
			while ($imp['i'] < count($imp['parts'])) {
				$this->unpackPart($imp['parts'][$imp['i']], $unpack);
				$imp['i']++;
				$this->save();
			}
			$root = self::findRoot($unpack);
			if ($root === '') {
				throw new OpmFail('The backup has no wp-content folder, so it isn\'t a WordPress site backup this can restore.', $this->diag('file', array(
					'Supported: All-in-One WP Migration (.wpress), Duplicator, UpdraftPlus (all parts in one folder), Jetpack and WordPress.com backups, a cPanel or DirectAdmin backup, or a zip or tar of the site with a .sql dump.',
					'For an export from Tools > Export, pick "Export file" as the source instead.',
				), array()));
			}
			$imp['sql'] = $this->pickSql($unpack, $root);
			if (!$imp['sql']) {
				throw new OpmFail('The backup has the site\'s files but no database dump (.sql).', $this->diag('file', array(
					'Some backups keep the database in a separate file (UpdraftPlus "-db.gz"). Put every part of the backup in one folder and pick the folder.',
				), array()));
			}
			$imp['root'] = $root;
			$this->log('Site files in ' . substr($root, strlen($this->dir) + 1) . ', database from ' . implode(', ', array_map('basename', $imp['sql'])));
			$imp['phase'] = 'db';
			$this->save();
		}
		if ($imp['phase'] === 'db') {
			$this->step('database', 'Importing the database');
			while ($imp['sql_i'] < count($imp['sql'])) {
				$off = (int) $imp['sql_off'];
				$this->importSql($imp['sql'][$imp['sql_i']], $off, !empty($imp['ai1wm']));
				$imp['sql_off'] = 0;
				$imp['sql_i']++;
				$this->save();
			}
			$imp['phase'] = 'site';
			$this->save();
		}
		if ($imp['phase'] === 'site') {
			$root = $imp['root'];
			$prefix = $this->dumpPrefix($root);
			$db = $this->dbConnect();
			$opt = function ($name) use ($db, $prefix) {
				$res = mysqli_query($db, 'SELECT option_value FROM `' . str_replace('`', '``', $prefix . 'options') . "` WHERE option_name = '" . mysqli_real_escape_string($db, $name) . "'");
				$row = $res ? mysqli_fetch_row($res) : null;
				return $row ? (string) $row[0] : '';
			};
			$wp = '';
			if (is_file($root . '/wp-includes/version.php') && preg_match('/\$wp_version\s*=\s*\'([^\']+)\'/', (string) file_get_contents($root . '/wp-includes/version.php'), $m)) {
				$wp = $m[1];
			}
			$pkg = is_file($unpack . '/package.json') ? json_decode((string) file_get_contents($unpack . '/package.json'), true) : null;
			if ($wp === '' && is_array($pkg) && isset($pkg['WordPress']['Version'])) {
				$wp = (string) $pkg['WordPress']['Version'];
			}
			if (!empty($imp['ai1wm']) && is_array($pkg)) {
				$this->ai1wmOptions($pkg, $root, $prefix);
			}
			$active = @unserialize($opt('active_plugins'), array('allowed_classes' => false));
			$this->s['info'] = array('wp' => $wp, 'php' => '', 'home' => $opt('home'), 'siteurl' => $opt('siteurl'), 'abspath' => '', 'root' => '', 'core' => '', 'content_dir' => '', 'prefix' => $prefix, 'config_rel' => 'wp-config.php', 'admin_email' => $opt('admin_email'), 'plugins' => is_array($active) ? $active : array(), 'platform' => '', 'jetpack' => false);
			if ($this->s['info']['home'] === '') {
				throw new OpmFail('The database in the backup has no WordPress settings (no ' . $prefix . 'options table with the site address).', $this->diag('file', array('The dump belongs to another database, or the backup is not complete.'), array()));
			}
			// what the backup tools add next to the site
			$junks = array('dup-installer', 'installer.php', 'installer-backup.php', '__MACOSX', 'database.sql', 'package.json', 'wp-content/plugins/openpanel-migrate');
			if ($root === $unpack) {
				$junks[] = 'sql';
			}
			foreach ($junks as $junk) {
				if (file_exists($root . '/' . $junk)) {
					is_dir($root . '/' . $junk) ? self::rmTree($root . '/' . $junk) : @unlink($root . '/' . $junk);
				}
			}
			// a dump left in the web root could be downloaded by anyone, password hashes and all
			foreach ($imp['sql'] as $sqlFile) {
				if (strpos($sqlFile, $root . '/') === 0 && is_file($sqlFile)) {
					@unlink($sqlFile);
					$this->log('Removed ' . substr($sqlFile, strlen($root) + 1) . ' from the site, it is in the database now');
				}
			}
			self::rmTree($this->dir . '/files');
			if (!rename($root, $this->dir . '/files')) {
				throw new Exception('Could not move the unpacked site into place.');
			}
			self::rmTree($unpack);
			$this->log('Backup of ' . $this->s['info']['home'] . (($wp !== '') ? ', WordPress ' . $wp : '') . ', table prefix ' . $prefix);
			$imp['phase'] = 'finalize';
			$this->save();
		}
		$this->finalize();
		$this->note('Restored from a backup file. Anything that changed on the old site after the backup was made is not here.');
	}

	// All-in-One WP Migration blanks the theme and the active plugins in its dump and keeps them in package.json, its own importer puts them back
	private function ai1wmOptions($pkg, $root, $prefix)
	{
		$db = $this->dbConnect();
		$opts = '`' . str_replace('`', '``', $prefix . 'options') . '`';
		$set = function ($name, $value) use ($db, $opts) {
			$this->q('UPDATE ' . $opts . " SET option_value = '" . mysqli_real_escape_string($db, $value) . "' WHERE option_name = '" . mysqli_real_escape_string($db, $name) . "'");
		};
		$themes = $root . '/wp-content/themes/';
		foreach (array('Template' => 'template', 'Stylesheet' => 'stylesheet') as $key => $name) {
			$theme = isset($pkg[$key]) ? (string) $pkg[$key] : '';
			if ($theme !== '' && self::safeRel($theme) && strpos($theme, '/') === false && is_dir($themes . $theme)) {
				$set($name, $theme);
			}
		}
		$plugins = array();
		foreach (isset($pkg['Plugins']) ? (array) $pkg['Plugins'] : array() as $p) {
			$p = (string) $p;
			if (self::safeRel($p) && is_file($root . '/wp-content/plugins/' . $p) && strpos($p, 'all-in-one-wp-migration') !== 0) {
				$plugins[] = $p;
			}
		}
		$set('active_plugins', serialize($plugins));
		$this->log('Theme ' . (isset($pkg['Stylesheet']) ? $pkg['Stylesheet'] : '?') . ' and ' . count($plugins) . ' active plugins taken from the backup\'s package.json');
	}

	// the table prefix of the imported dump: wp-config.php's when its tables are there, otherwise the one with an options and a posts table
	private function dumpPrefix($root)
	{
		$cfg = is_file($root . '/wp-config.php') ? (string) file_get_contents($root . '/wp-config.php') : '';
		$want = preg_match('/\$table_prefix\s*=\s*[\'"]([^\'"]*)[\'"]/', $cfg, $m) ? $m[1] : '';
		$names = array();
		$res = mysqli_query($this->dbConnect(), 'SHOW TABLES');
		while ($res && ($r = mysqli_fetch_row($res))) {
			$names[$r[0]] = true;
		}
		if ($want !== '' && isset($names[$want . 'options'])) {
			return $want;
		}
		foreach (array_keys($names) as $n) {
			if (substr($n, -7) === 'options' && isset($names[substr($n, 0, -7) . 'posts'])) {
				return substr($n, 0, -7);
			}
		}
		return 'wp_';
	}

	// a request the panel left for this run: sync the changes, or finish up
	private function request()
	{
		foreach (array('finish', 'sync') as $kind) {
			$file = $this->dir . '/' . $kind . '.json';
			if (is_file($file)) {
				$r = json_decode((string) file_get_contents($file), true);
				@unlink($file);
				$r = is_array($r) ? $r : array();
				$r['kind'] = $kind;
				return $r;
			}
		}
		return null;
	}

	public function run()
	{
		try {
			$req = $this->request();
			if ($req && $req['kind'] === 'finish' && $this->s['finalized']) {
				$this->finish($req);
				$this->s['status'] = 'done';
				$this->save();
				return;
			}
			if ($req && $req['kind'] === 'sync' && $this->s['finalized'] && $this->live()) {
				$last = $this->s['sync'] ? (int) $this->s['sync']['last'] : 0;
				$n = $this->s['sync'] ? (int) $this->s['sync']['n'] : 0;
				$this->s['sync'] = array('phase' => 'start', 'n' => $n + 1, 'maint' => !empty($req['maintenance']), 'tables' => array(), 'files' => 0, 'gone' => 0, 'started' => time(), 'last' => $last);
			}
			if ($this->cancelled()) {
				throw new OpmCancel('cancelled');
			}
			$this->applyResume();
			$this->s['status'] = 'running';
			$this->s['error'] = '';
			$this->s['diag'] = null;
			$this->s['waiting'] = '';
			$this->save();
			if ($this->s['finalized'] && $this->s['sync'] && $this->s['sync']['phase'] !== 'done') {
				$this->sync();
				$this->s['message'] = 'Changes from the old site are copied over';
			} elseif (!$this->s['finalized']) {
				$source = isset($this->job['source']) ? (string) $this->job['source'] : '';
				if ($source === 'wxr') {
					$this->wxr();
				} elseif ($source === 'archive') {
					$this->archive();
				} else {
					$this->connect();
					$this->database();
					$this->files();
					$this->finalize();
				}
				$this->s['message'] = 'The site is moved';
				$this->s['done_at'] = time();
			}
			if ($this->live() && $this->s['maint'] && $this->s['seen_agent']) {
				$this->maintenance(false);
			}
			// the plugin stays on the old site for a later sync, until the user finishes or it expires
			$this->s['agent_kept'] = $this->live() && $this->s['agent_removed'] !== true;
			self::rmTree($this->dir . '/files');
			self::rmTree($this->dir . '/unpack');
			self::rmTree($this->dir . '/wxr');
			self::rmTree($this->dir . '/download');
			$this->s['status'] = 'done';
			$this->s['step'] = 'done';
			$this->log('Done');
		} catch (OpmCancel $e) {
			$this->ignoreCancel = true;
			if ($this->s['finalized']) {
				@unlink($this->dir . '/cancel');
				// the site is in place already, a stopped sync leaves it as it was
				$this->dropSync();
				if ($this->s['maint'] && $this->s['seen_agent']) {
					$this->maintenance(false);
				}
				$this->s['status'] = 'done';
				$this->s['step'] = 'done';
				$this->s['message'] = 'The sync was stopped, the site is as it was before it';
				$this->log('Sync stopped');
			} else {
				if ($this->s['seen_agent']) {
					$this->removeAgent();
				}
				$this->s['status'] = 'cancelled';
				$this->s['message'] = 'Cancelled';
				$this->log('Cancelled');
			}
		} catch (OpmNeedsAgent $e) {
			$this->stopped();
			$this->s['status'] = 'needs_agent';
			$this->s['agent_ok'] = false;
			$this->s['error'] = $e->getMessage();
			$this->s['diag'] = $e->diag;
			$this->log($e->getMessage());
		} catch (OpmFail $e) {
			$this->stopped();
			$this->s['status'] = 'failed';
			$this->s['error'] = $e->getMessage();
			$this->s['diag'] = $e->diag ? $e->diag : $this->diag('error', array(), array('retry'));
			$this->log('Stopped: ' . $e->getMessage());
		} catch (Exception $e) {
			$this->stopped();
			$this->s['status'] = 'failed';
			$this->s['error'] = $e->getMessage();
			$this->s['diag'] = $this->diag('error', array(), array('retry'));
			$this->log('Failed: ' . $e->getMessage());
		}
		$this->save();
	}
}

$dir = __DIR__;
$lock = fopen($dir . '/lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
	exit(0);
}
try {
	$w = new OpmWorker($dir);
} catch (Exception $e) {
	file_put_contents($dir . '/state.json', json_encode(array('status' => 'failed', 'error' => $e->getMessage(), 'heartbeat' => time())));
	exit(1);
}
register_shutdown_function(function () use ($w) {
	$err = error_get_last();
	if ($w->s['status'] === 'running' && $err && in_array($err['type'], array(E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE), true)) {
		$w->s['status'] = 'failed';
		$w->s['error'] = 'The migration worker crashed: ' . $err['message'];
		$w->log($w->s['error']);
		$w->save();
	}
});
$w->run();

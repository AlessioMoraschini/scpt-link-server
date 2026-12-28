<?php
/*
 * SCPT Link Server - the dashboard: current numbers, charts over time and the list of people. Plain HTML with inline SVG, no
 * JavaScript and no outside library, so it works inside the WordPress admin and in the standalone page alike.
 * (the script that keeps it up to date is the one of live()).
 *
 * What it shows is what the server knows: counters per hour (no message, no address history) and the current user records.
 * Addresses are masked; times are UTC.
 */

namespace ScptLink;

final class Dashboard {

	private function __construct() {
	}

	public static function esc($s) {
		return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
	}

	public static function bytes($n) {
		$units = array('B', 'KB', 'MB', 'GB', 'TB');
		$i = 0;
		$n = (float) $n;
		while ($n >= 1024 && $i < count($units) - 1) {
			$n /= 1024;
			$i++;
		}
		return ($i === 0 ? (string) (int) $n : number_format($n, $n >= 100 ? 0 : 1)) . ' ' . $units[$i];
	}

	/** Address without its last part: a.b.*.* or the first two groups of an IPv6 address */
	public static function maskIp($ip) {
		if ($ip === null || $ip === '') {
			return "\u{2014}";
		}
		if (strpos($ip, ':') !== false) {
			$g = explode(':', $ip);
			return $g[0] . ':' . (isset($g[1]) ? $g[1] : '') . '::*';
		}
		$p = explode('.', $ip);
		return count($p) === 4 ? $p[0] . '.' . $p[1] . '.*.*' : '*';
	}

	public static function ago($seconds) {
		if ($seconds < 90) {
			return $seconds . ' s ago';
		}
		if ($seconds < 5400) {
			return (int) round($seconds / 60) . ' min ago';
		}
		if ($seconds < 172800) {
			return (int) round($seconds / 3600) . ' h ago';
		}
		return (int) round($seconds / 86400) . ' d ago';
	}

	public static function css() {
		return '<style>
.scptd{--surface:#fff;--card:#f6f7f7;--line:#dcdcde;--ink:#1d2327;--ink2:#50575e;--s1:#257de0;--s1a:rgba(37,125,224,.14);--ok:#008a17;--off:#8c8f94;
color:var(--ink);font-size:13px;max-width:1180px}
@media (prefers-color-scheme:dark){.scptd.scptd-auto{--surface:#191919;--card:#232323;--line:#3a3a3a;--ink:#efefef;--ink2:#9c9c9c;--s1:#338ced;--s1a:rgba(51,140,237,.18);--ok:#0aac23}}
.scptd *{box-sizing:border-box}
.scptd-head{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between;margin:12px 0}
.scptd-range a{display:inline-block;padding:4px 12px;border:1px solid var(--line);color:var(--ink);text-decoration:none;margin-right:-1px;background:var(--surface)}
.scptd-range a.on{background:var(--s1);border-color:var(--s1);color:#fff}
.scptd-kpis{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;margin-bottom:14px}
.scptd-kpi{background:var(--card);border:1px solid var(--line);padding:10px 12px}
.scptd-kpi b{display:block;font-size:24px;font-weight:600;line-height:1.2}
.scptd-kpi span{color:var(--ink2)}
.scptd-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:12px;margin-bottom:14px}
.scptd-card{background:var(--surface);border:1px solid var(--line);padding:10px 12px}
.scptd-card h3{margin:0 0 2px;font-size:13px}
.scptd-card p{margin:0 0 6px;color:var(--ink2)}
.scptd svg{width:100%;height:auto;display:block}
.scptd svg text{fill:var(--ink2);font-size:11px;font-family:inherit}
.scptd svg .val{fill:var(--ink);font-size:12px;font-weight:600}
.scptd table{border-collapse:collapse;width:100%;background:var(--surface)}
.scptd th,.scptd td{text-align:left;padding:5px 8px;border-bottom:1px solid var(--line)}
.scptd th{color:var(--ink2);font-weight:600}
.scptd-dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:6px;background:var(--off)}
.scptd-dot.on{background:var(--ok)}
.scptd details{margin:8px 0}
.scptd-note{color:var(--ink2);margin:6px 0 14px}
</style>';
	}

	/**
	 * @param string $baseUrl page address; "days" is added to it for the range links
	 * @param bool   $auto    follow the dark colour scheme of the system (the standalone page); inside WordPress it stays light
	 */
	public static function render(Store $store, Config $cfg, $now, $days, $baseUrl, $auto = false) {
		$days = in_array($days, array(1, 7, 30), true) ? $days : 7;
		$bucket = $days > 7 ? 86400 : 3600;
		$since = $now - $days * 86400;
		$start = intdiv($since, $bucket) * $bucket;
		$end = intdiv($now, $bucket) * $bucket;
		$names = array('req', 'presence', 'lookup', 'pipe_new', 'pipe_chunks', 'pipe_bytes', 'mb_put', 'mb_bytes', 'mb_get', 'new_users', 'denied', 'ratelimited');
		$sum = array();
		$peak = array();
		foreach ($names as $n) {
			$sum[$n] = array();
		}
		$totals = array_fill_keys($names, 0);
		foreach ($store->statsSince($since) as $r) {
			$b = intdiv((int) $r['hr'], $bucket) * $bucket;
			$m = $r['metric'];
			$v = (int) $r['val'];
			if ($m === 'online_max') {
				$peak[$b] = max(isset($peak[$b]) ? $peak[$b] : 0, $v);
			} elseif (isset($sum[$m])) {
				$sum[$m][$b] = (isset($sum[$m][$b]) ? $sum[$m][$b] : 0) + $v;
				$totals[$m] += $v;
			}
		}
		$series = function ($map) use ($start, $end, $bucket) {
			$out = array();
			for ($t = $start; $t <= $end; $t += $bucket) {
				$out[] = array($t, isset($map[$t]) ? $map[$t] : 0);
			}
			return $out;
		};
		$online = $store->onlineCount($now);
		$list = $store->usersList(60);

		$h = self::css() . '<div class="scptd' . ($auto ? ' scptd-auto' : '') . '">';
		$h .= '<div class="scptd-head"><div class="scptd-range">';
		foreach (array(1 => '24 hours', 7 => '7 days', 30 => '30 days') as $d => $label) {
			$h .= '<a class="' . ($d === $days ? 'on' : '') . '" href="' . self::esc($baseUrl . (strpos($baseUrl, '?') === false ? '?' : '&') . 'days=' . $d) . '">' . $label . '</a>';
		}
		$h .= '</div><span class="scptd-note" style="margin:0">All times UTC &middot; ' . ($bucket === 3600 ? 'hourly' : 'daily') . ' values &middot; addresses are masked</span></div>';

		$kpis = array(
			array('Online now', $online),
			array('Registered users', $store->countUsers()),
			array('Active in 24 h', $store->activeSince($now - 86400)),
			array('Active in 7 days', $store->activeSince($now - 7 * 86400)),
			array('Open connections', $store->pipesActive($now)),
			array('Messages waiting', $store->mailCount() . ' (' . self::bytes($store->mailBytes()) . ')'),
			array('New users, ' . $days . ' d', $totals['new_users']),
			array('Relayed, ' . $days . ' d', self::bytes($totals['pipe_bytes'])),
			array('Refused, ' . $days . ' d', $totals['denied'] + $totals['ratelimited']),
		);
		$h .= '<div class="scptd-kpis">';
		foreach ($kpis as $k) {
			$h .= '<div class="scptd-kpi"><b>' . self::esc($k[1]) . '</b><span>' . self::esc($k[0]) . '</span></div>';
		}
		$h .= '</div><div class="scptd-grid">';
		$h .= self::card('People online', 'Highest number online in each period', self::chart($series($peak), 'line', null));
		$h .= self::card('Requests', 'Calls answered by the server', self::chart($series($sum['req']), 'bar', null));
		$h .= self::card('Live connections opened', 'Chats that went through the server', self::chart($series($sum['pipe_new']), 'bar', null));
		$h .= self::card('Traffic relayed', 'Encrypted bytes passed on (the server cannot read them)', self::chart($series($sum['pipe_bytes']), 'bar', 'bytes'));
		$h .= self::card('Messages stored', 'Sealed messages left for contacts who were offline', self::chart($series($sum['mb_put']), 'bar', null));
		$h .= self::card('Address updates and lookups', 'Presence updates received', self::chart($series($sum['presence']), 'line', null));
		$h .= '</div>' . self::diary($store->diary(), $cfg, $now);

		$h .= '<h3>People</h3><table><thead><tr><th>Status</th><th>User name</th><th>Shown as</th><th>Application</th><th>Last seen</th><th>Updates</th></tr></thead><tbody>';
		if (!$list) {
			$h .= '<tr><td colspan="6">Nobody has registered yet.</td></tr>';
		}
		foreach ($list as $u) {
			$on = (int) $u['last_seen'] >= $now - $cfg->int('online_window');
			$h .= '<tr><td><span class="scptd-dot' . ($on ? ' on' : '') . '"></span>' . ($on ? 'online' : 'offline') . '</td><td>' . self::esc($u['username'] === null ? "\u{2014}" : $u['username'])
				. '</td><td>' . self::esc($u['name'] === '' ? "\u{2014}" : $u['name']) . '</td><td>' . self::esc($u['app'] === '' ? "\u{2014}" : $u['app'])
				. '</td><td>' . self::esc(self::ago($now - (int) $u['last_seen'])) . '</td><td>' . (int) $u['updates'] . '</td></tr>';
		}
		$h .= '</tbody></table>';
		$h .= '<p class="scptd-note">The server stores public keys, the names people chose, encrypted addresses that only the intended contact can open (forgotten after '
			. (int) ($cfg->int('ip_ttl') / 60) . ' minutes without news), sealed messages until picked up or expired, hourly counters and, only while it is on, the connection diary. It cannot read messages.</p>';

		$h .= '<details><summary>Table of the data in the charts</summary><table><thead><tr><th>Period (UTC)</th><th>Online peak</th><th>Requests</th><th>Connections</th><th>Relayed</th><th>Messages stored</th><th>Presence</th></tr></thead><tbody>';
		$rowsP = $series($peak);
		$rowsR = $series($sum['req']);
		$rowsC = $series($sum['pipe_new']);
		$rowsB = $series($sum['pipe_bytes']);
		$rowsM = $series($sum['mb_put']);
		$rowsS = $series($sum['presence']);
		for ($i = count($rowsP) - 1; $i >= 0; $i--) {
			$h .= '<tr><td>' . gmdate($bucket === 3600 ? 'Y-m-d H:00' : 'Y-m-d', $rowsP[$i][0]) . '</td><td>' . $rowsP[$i][1] . '</td><td>' . $rowsR[$i][1] . '</td><td>' . $rowsC[$i][1]
				. '</td><td>' . self::bytes($rowsB[$i][1]) . '</td><td>' . $rowsM[$i][1] . '</td><td>' . $rowsS[$i][1] . '</td></tr>';
		}
		$h .= '</tbody></table></details></div>';
		return $h;
	}

	/** The connection diary: meetings, then calls and errors, then the same as text to be copied */
	private static function diary(Diary $diary, Config $cfg, $now) {
		$h = '<h3 id="diary">Connection diary</h3>';
		$meetings = $diary->meetings($now);
		$lines = $diary->lines($now);
		$until = $diary->isOn($now) ? 'On.' : 'Off: nothing is being written.';
		$h .= '<p class="scptd-note">' . $until . ' It says why people do not reach each other. No address, name, key or content: the codes stand for a device or a meeting, change every day. Lines are kept: '
			. self::esc(Diary::keepText($cfg->int('diary_keep'))) . ', at most ' . (int) $cfg->int('diary_max_mb') . ' MB; the newest are shown.</p>';
		if (!$meetings && !$lines) {
			return $h;
		}
		$text = "SCPT Link Server " . Api::VERSION . " - connection diary (UTC)\n\nMeetings\n";
		$h .= '<table><thead><tr><th>Meeting</th><th>Code</th><th>What happened</th><th>Lasted</th><th>Pieces: caller / answerer</th><th>Data</th></tr></thead><tbody>';
		foreach ($meetings as $m) {
			$row = array(gmdate('M j H:i:s', $m['started']), $m['who'], Diary::verdict($m, $now), ((int) $m['last'] - (int) $m['started']) . ' s',
				(int) $m['sent0'] . ' / ' . (int) $m['sent1'], self::bytes($m['bytes']));
			$h .= '<tr><td>' . implode('</td><td>', array_map(array(__CLASS__, 'esc'), $row)) . '</td></tr>';
			$text .= implode(' | ', $row) . "\n";
		}
		$h .= ($meetings ? '' : '<tr><td colspan="6">No meeting: no two apps tried to reach each other through this server.</td></tr>') . '</tbody></table>';
		$h .= '<table><thead><tr><th>Last time</th><th>Device</th><th>Call</th><th>Result</th><th>Meaning</th><th>Detail</th><th>Times</th></tr></thead><tbody>';
		$text .= "\nCalls and errors\n";
		foreach ($lines as $l) {
			$row = array(gmdate('M j H:i:s', $l['last']), $l['who'] === '' ? "\u{2014}" : $l['who'], $l['what'], $l['result'], Diary::explain($l['what'], $l['result']), $l['detail'], (int) $l['n']);
			$h .= '<tr><td>' . implode('</td><td>', array_map(array(__CLASS__, 'esc'), $row)) . '</td></tr>';
			$text .= implode(' | ', $row) . "\n";
		}
		return $h . '</tbody></table><details><summary>The diary as text, to copy</summary><textarea readonly rows="12" style="width:100%;font-family:monospace">' . self::esc($text) . '</textarea></details>';
	}

	/**
	 * Puts the dashboard in a box that is loaded again every few seconds while the page is in sight. The next request leaves only
	 * after the answer to the one before; when the server does not answer the wait grows. It stops while text is being selected.
	 *
	 * @param string $url where the same dashboard can be read alone, @param string $nonce for a Content-Security-Policy, or empty
	 */
	public static function live($html, $url, $seconds, $nonce = '') {
		if ($seconds < 1) {
			return $html;
		}
		$js = '(function(){var box=document.getElementById("scptd-live"),note=document.getElementById("scptd-state"),url=' . json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP)
			. ',every=' . (int) $seconds . ',wait=every;'
			. 'function name(d){var s=d.querySelector("summary");return s?s.textContent:"";}'
			. 'function busy(){var s=window.getSelection(),a=document.activeElement;return(s&&!s.isCollapsed&&box.contains(s.anchorNode))||(a&&a.tagName==="TEXTAREA"&&box.contains(a));}'
			. 'function next(){setTimeout(run,wait*1000);}'
			. 'function run(){if(document.hidden||busy()){next();return;}'
			. 'fetch(url,{credentials:"same-origin",cache:"no-store"}).then(function(r){if(!r.ok){throw r.status;}return r.text();}).then(function(t){'
			. 'if(t.indexOf("scptd-kpis")<0){throw 0;}if(busy()){return;}var open=[];box.querySelectorAll("details[open]").forEach(function(d){open.push(name(d));});'
			. 'box.innerHTML=t;box.querySelectorAll("details").forEach(function(d){d.open=open.indexOf(name(d))>=0;});wait=every;'
			. 'note.textContent="Live: updated every "+every+" s, last at "+new Date().toLocaleTimeString();'
			. '}).catch(function(){wait=Math.min(60,wait*2);note.textContent="Not updating now: next try in "+wait+" s. If it lasts, reload the page.";}).then(next);}'
			. 'next();})();';
		return '<p id="scptd-state" style="color:#787c82;margin:6px 0">Live: updated every ' . (int) $seconds . ' s</p><div id="scptd-live">' . $html . '</div><script'
			. ($nonce === '' ? '' : ' nonce="' . self::esc($nonce) . '"') . '>' . $js . '</script>';
	}

	private static function card($title, $sub, $svg) {
		return '<div class="scptd-card"><h3>' . self::esc($title) . '</h3><p>' . self::esc($sub) . '</p>' . $svg . '</div>';
	}

	/** Round-ish top for the axis: 1, 2, 5 times a power of ten */
	private static function niceMax($v) {
		if ($v <= 0) {
			return 1;
		}
		$p = pow(10, floor(log10($v)));
		foreach (array(1, 2, 5, 10) as $m) {
			if ($v <= $m * $p) {
				return $m * $p;
			}
		}
		return 10 * $p;
	}

	/**
	 * One series, one axis. Thin line with a light area, or thin bars; the last value is written next to the end of the series
	 * and every point has a hover title.
	 *
	 * @param array[] $points [time, value]
	 */
	private static function chart(array $points, $kind, $unit) {
		$w = 520;
		$h = 150;
		$left = 46;
		$right = 56;
		$top = 10;
		$bottom = 20;
		$max = 0;
		foreach ($points as $p) {
			$max = max($max, $p[1]);
		}
		if ($max === 0) {
			return '<svg viewBox="0 0 ' . $w . ' 60" role="img" aria-label="No data yet"><text x="' . ($w / 2) . '" y="34" text-anchor="middle">No data in this period yet</text></svg>';
		}
		$top_v = self::niceMax($max);
		$fmt = function ($v) use ($unit) {
			return $unit === 'bytes' ? Dashboard::bytes($v) : number_format($v);
		};
		$n = count($points);
		$pw = $w - $left - $right;
		$ph = $h - $top - $bottom;
		$x = function ($i) use ($n, $pw, $left) {
			return $left + ($n > 1 ? $pw * $i / ($n - 1) : $pw / 2);
		};
		$y = function ($v) use ($top_v, $ph, $top) {
			return $top + $ph - $ph * $v / $top_v;
		};
		$s = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="Chart">';
		foreach (array(0, 0.5, 1) as $f) {
			$yy = round($y($top_v * $f), 1);
			$s .= '<line x1="' . $left . '" x2="' . ($w - $right) . '" y1="' . $yy . '" y2="' . $yy . '" stroke="var(--line)" stroke-width="1"/>';
			$s .= '<text x="' . ($left - 6) . '" y="' . ($yy + 3) . '" text-anchor="end">' . self::esc($fmt($top_v * $f)) . '</text>';
		}
		$daily = $n > 1 && ($points[1][0] - $points[0][0]) >= 86400;
		foreach (array(0, (int) floor(($n - 1) / 2), $n - 1) as $i) {
			if ($i < 0 || $i >= $n) {
				continue;
			}
			$anchor = $i === 0 ? 'start' : ($i === $n - 1 ? 'end' : 'middle');
			$s .= '<text x="' . round($x($i), 1) . '" y="' . ($h - 5) . '" text-anchor="' . $anchor . '">' . gmdate($daily ? 'M j' : 'M j H:00', $points[$i][0]) . '</text>';
		}
		if ($kind === 'bar') {
			$bw = max(1.5, min(14, $pw / max(1, $n) - 2));
			foreach ($points as $i => $p) {
				$bh = $ph * $p[1] / $top_v;
				if ($p[1] > 0) {
					$s .= '<rect x="' . round($x($i) - $bw / 2, 1) . '" y="' . round($top + $ph - $bh, 1) . '" width="' . round($bw, 1) . '" height="' . round(max(1, $bh), 1) . '" rx="1.5" fill="var(--s1)"/>';
				}
			}
		} else {
			$d = '';
			foreach ($points as $i => $p) {
				$d .= ($i === 0 ? 'M' : 'L') . round($x($i), 1) . ' ' . round($y($p[1]), 1) . ' ';
			}
			$s .= '<path d="' . $d . 'L' . round($x($n - 1), 1) . ' ' . ($top + $ph) . ' L' . round($x(0), 1) . ' ' . ($top + $ph) . ' Z" fill="var(--s1a)"/>';
			$s .= '<path d="' . $d . '" fill="none" stroke="var(--s1)" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>';
		}
		$last = $points[$n - 1];
		$s .= '<circle cx="' . round($x($n - 1), 1) . '" cy="' . round($y($last[1]), 1) . '" r="4" fill="var(--s1)" stroke="var(--surface)" stroke-width="2"/>';
		$s .= '<text class="val" x="' . round($x($n - 1) + 8, 1) . '" y="' . round($y($last[1]) + 4, 1) . '">' . self::esc($fmt($last[1])) . '</text>';
		$slot = $pw / max(1, $n);
		foreach ($points as $i => $p) {
			$s .= '<rect x="' . round($x($i) - $slot / 2, 1) . '" y="' . $top . '" width="' . round($slot, 1) . '" height="' . $ph . '" fill="transparent"><title>'
				. self::esc(gmdate($daily ? 'Y-m-d' : 'Y-m-d H:00', $p[0]) . ' UTC: ' . $fmt($p[1])) . '</title></rect>';
		}
		return $s . '</svg>';
	}
}

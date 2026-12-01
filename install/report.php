<?php

/*
 * email_ratelimit - who is hitting the limits?
 *
 * Read-only: it looks at the generated rspamd config, the rspamd log and the
 * Redis counters, and prints what is currently limited and who ran into it.
 *
 *   php install/report.php                 # last 20 hits + live counters
 *   php install/report.php --hits 100      # more history
 *   php install/report.php --log /other/rspamd.log
 *
 * A hit is a message rspamd answered with a 4xx ("soft reject"), so the sending
 * server retries later; the mail is not lost. The counters live in Redis under
 * erl:<interval>:<window>:<dir>:<who> and reset when the window rolls over.
 */

if(PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== realpath(__FILE__)) {
	http_response_code(403);
	die("This script must be run from the command line.\n");
}

define('ERL_REPORT_CONF', '/etc/rspamd/email_ratelimit.conf.lua');
define('ERL_REPORT_LOG', '/var/log/rspamd/rspamd.log');

/** 3600 -> "1 hour" */
function erl_report_interval($seconds) {
	$seconds = (int)$seconds;
	$names = array(86400 => 'day', 3600 => 'hour', 60 => 'minute');
	foreach($names as $size => $name) {
		if($seconds >= $size && $seconds % $size === 0) {
			$n = $seconds / $size;
			return $n . ' ' . $name . ($n === 1 ? '' : 's');
		}
	}
	return $seconds . ' second' . ($seconds === 1 ? '' : 's');
}

/**
 * Pull the settings out of the generated Lua config.
 * Returns array with enabled/out/in or null when the file is unreadable.
 */
function erl_report_config($file) {
	$txt = @file_get_contents($file);
	if($txt === false) return null;

	$out = array('enabled' => false, 'out' => null, 'in' => null, 'mailboxes' => 0, 'external' => 0);

	if(preg_match('/^\s*enabled\s*=\s*(true|false)/m', $txt, $m)) $out['enabled'] = ($m[1] === 'true');

	foreach(array('out', 'in_') as $block) {
		if(preg_match('/^\s*' . preg_quote($block, '/') . '\s*=\s*\{([^}]*)\}/m', $txt, $m)) {
			$body = $m[1];
			$entry = array('enabled' => false, 'limit' => 0, 'interval' => 0);
			if(preg_match('/enabled\s*=\s*(true|false)/', $body, $e)) $entry['enabled'] = ($e[1] === 'true');
			if(preg_match('/limit\s*=\s*(\d+)/', $body, $l)) $entry['limit'] = (int)$l[1];
			if(preg_match('/interval\s*=\s*(\d+)/', $body, $i)) $entry['interval'] = (int)$i[1];
			$out[$block === 'in_' ? 'in' : 'out'] = $entry;
		}
	}

	if(preg_match_all('/^\s*\[["\']?([^\]"\']+)["\']?\]\s*=\s*\{/m', $txt, $m)) {
		$out['mailboxes'] = count($m[1]);
	}

	return $out;
}

/** erl:3600:497000:out:user@example.com -> array(interval, window, dir, who) */
function erl_report_key($key) {
	if(!preg_match('/^erl:(\d+):(\d+):([a-z]+):(.*)$/s', $key, $m)) return null;
	return array(
		'interval' => (int)$m[1],
		'window'   => (int)$m[2],
		'dir'      => $m[3],
		'who'      => $m[4],
	);
}

/**
 * One "who hit the limit" log record, as written by the Lua module:
 *   2026-11-24 02:33:00 #123(main) <id>; lua; email_ratelimit.lua:196: erl DEFER erl:60:...:out:x (3/2): scope
 */
function erl_report_parse_line($line) {
	if(strpos($line, 'erl DEFER ') === false) return null;

	$hit = array('time' => '', 'key' => '', 'count' => 0, 'limit' => 0, 'scope' => '', 'dir' => '', 'who' => '');

	if(preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', $line, $m)) $hit['time'] = $m[1];

	if(preg_match('/erl DEFER\s+(\S+)\s+\((\d+)\/(\d+)\):\s*(.*)$/', $line, $m)) {
		$hit['key']   = $m[1];
		$hit['count'] = (int)$m[2];
		$hit['limit'] = (int)$m[3];
		$hit['scope'] = trim($m[4]);

		$parsed = erl_report_key($hit['key']);
		if($parsed !== null) {
			$hit['dir'] = $parsed['dir'];
			$hit['who'] = $parsed['who'];
		}
	}

	if($hit['key'] === '') return null;

	return $hit;
}

/** Read the tail of a possibly large log file. */
function erl_report_read_tail($file, $bytes = 2097152) {
	if(!is_readable($file)) return false;
	$size = filesize($file);
	$fp = @fopen($file, 'rb');
	if(!$fp) return false;
	if($size > $bytes) fseek($fp, -$bytes, SEEK_END);
	$data = stream_get_contents($fp);
	fclose($fp);
	return $data === false ? false : $data;
}

/** All limit hits in the log, oldest first. */
function erl_report_hits($file, $tail_bytes = 2097152) {
	$data = erl_report_read_tail($file, $tail_bytes);
	if($data === false) return null;

	$hits = array();
	foreach(explode("\n", $data) as $line) {
		$hit = erl_report_parse_line($line);
		if($hit !== null) $hits[] = $hit;
	}
	return $hits;
}

/** Current Redis counters, biggest first. */
function erl_report_counters($redis_cli = null) {
	if($redis_cli === null) {
		foreach(array('redis-cli', '/usr/bin/redis-cli') as $candidate) {
			$path = trim((string)@shell_exec('command -v ' . escapeshellarg($candidate) . ' 2>/dev/null'));
			if($path !== '') { $redis_cli = $path; break; }
			if(is_executable($candidate)) { $redis_cli = $candidate; break; }
		}
	}
	if($redis_cli === null) return null;

	$keys = (string)@shell_exec(escapeshellarg($redis_cli) . ' --scan --pattern ' . escapeshellarg('erl:*') . ' 2>/dev/null');
	$rows = array();

	foreach(explode("\n", trim($keys)) as $key) {
		$key = trim($key);
		if($key === '') continue;

		$parsed = erl_report_key($key);
		if($parsed === null) continue;

		$count = (int)trim((string)@shell_exec(escapeshellarg($redis_cli) . ' GET ' . escapeshellarg($key) . ' 2>/dev/null'));
		$ttl   = (int)trim((string)@shell_exec(escapeshellarg($redis_cli) . ' TTL ' . escapeshellarg($key) . ' 2>/dev/null'));

		$parsed['count'] = $count;
		$parsed['ttl']   = $ttl;
		$rows[] = $parsed;
	}

	usort($rows, function($a, $b) { return $b['count'] - $a['count']; });
	return $rows;
}

/** Seconds until the current window rolls over (the counters reset then). */
function erl_report_window_left($interval) {
	$interval = (int)$interval;
	if($interval <= 0) return 0;
	return $interval - (time() % $interval);
}

function erl_report_main($argv) {
	$hits_wanted = 20;
	$log = ERL_REPORT_LOG;

	for($i = 1; $i < count($argv); $i++) {
		if($argv[$i] === '--hits' && isset($argv[$i + 1])) {
			$hits_wanted = max(1, (int)$argv[++$i]);
		} elseif(strpos($argv[$i], '--hits=') === 0) {
			$hits_wanted = max(1, (int)substr($argv[$i], 7));
		} elseif($argv[$i] === '--log' && isset($argv[$i + 1])) {
			$log = $argv[++$i];
		} elseif(strpos($argv[$i], '--log=') === 0) {
			$log = substr($argv[$i], 6);
		} elseif($argv[$i] === '--help' || $argv[$i] === '-h') {
			echo "Usage: php install/report.php [--hits N] [--log PATH]\n";
			return 0;
		}
	}

	echo "email_ratelimit report\n";
	echo str_repeat('=', 60) . "\n\n";

	//* configuration
	$config = erl_report_config(ERL_REPORT_CONF);
	if($config === null) {
		echo "Configuration\n";
		echo "  cannot read " . ERL_REPORT_CONF . "\n";
		echo "  is the extension installed and has the ISPConfig server run since?\n\n";
	} else {
		echo "Configuration\n";
		echo "  module:  " . ($config['enabled'] ? 'enabled' : 'DISABLED') . "\n";
		foreach(array('out' => 'outgoing', 'in' => 'incoming') as $k => $label) {
			$c = $config[$k];
			if($c === null) { echo sprintf("  %-8s unset\n", $label . ':'); continue; }
			if(!$c['enabled'] || $c['limit'] <= 0) {
				echo sprintf("  %-8s %s\n", $label . ':', 'not limited');
				continue;
			}
			echo sprintf("  %-8s %d message(s) per %s\n", $label . ':', $c['limit'], erl_report_interval($c['interval']));
			if($c['interval'] > 0) {
				echo sprintf("  %-8s resets in %d second(s)\n", '', erl_report_window_left($c['interval']));
			}
		}
		if(!empty($config['mailboxes'])) {
			echo sprintf("  overrides %d mailbox(es)/domain(s) with their own limits\n", $config['mailboxes']);
		}
		echo "\n";
	}

	//* hits
	echo "Limit hits (soft rejects; the sender retries later)\n";

	$hits = erl_report_hits($log);
	if($hits === null) {
		echo "  cannot read $log\n";
		echo "  pass --log PATH if rspamd writes somewhere else\n\n";
	} elseif(empty($hits)) {
		echo "  none in the readable part of $log\n";
		echo "  (a hit is logged as 'erl DEFER'; logs rotate, so history is limited)\n\n";
	} else {
		$recent = array_slice($hits, -$hits_wanted);
		echo sprintf("  %d hit(s) found, last %d:\n", count($hits), count($recent));
		foreach($recent as $hit) {
			printf("  %s  %-8s %-40s %d/%d  %s\n",
				$hit['time'] !== '' ? $hit['time'] : '?',
				$hit['dir'] !== '' ? $hit['dir'] : '?',
				$hit['who'] !== '' ? $hit['who'] : $hit['key'],
				$hit['count'],
				$hit['limit'],
				$hit['scope']
			);
		}
		echo "\n";
	}

	//* counters
	echo "Counters in the current window\n";
	$rows = erl_report_counters();
	if($rows === null) {
		echo "  redis-cli not found - install redis-tools or inspect Redis by hand:\n";
		echo "    redis-cli --scan --pattern 'erl:*'\n\n";
	} elseif(empty($rows)) {
		echo "  none (no limited mail in the current window)\n\n";
	} else {
		echo "  " . count($rows) . " counter(s), busiest first:\n";
		foreach(array_slice($rows, 0, $hits_wanted) as $row) {
			printf("  %-8s %-40s %d message(s), window ends in %d s\n",
				$row['dir'],
				$row['who'],
				$row['count'],
				erl_report_window_left($row['interval'])
			);
		}
		echo "\n";
	}

	echo "Useful commands\n";
	echo "  redis-cli --scan --pattern 'erl:*'      # raw counters\n";
	echo "  grep 'erl DEFER' $log | tail -20        # raw hits\n";
	echo "  tail -f $log | grep erl                 # watch live\n";

	return 0;
}

if(realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
	exit(erl_report_main($argv));
}

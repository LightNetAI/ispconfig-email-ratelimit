<?php

/*
 * Hermetic tests for install/report.php (parsing and formatting only; no
 * Redis, no rspamd, no running mail).
 */

$repo = dirname(__DIR__);
require_once $repo . '/install/report.php';

$pass = 0;
$fail = 0;

function check($what, $cond) {
	global $pass, $fail;
	if($cond) { $pass++; echo "  ok   $what\n"; }
	else { $fail++; echo "  FAIL $what\n"; }
}

echo "intervals\n";
check('1 hour', erl_report_interval(3600) === '1 hour');
check('6 hours', erl_report_interval(21600) === '6 hours');
check('1 day', erl_report_interval(86400) === '1 day');
check('1 minute', erl_report_interval(60) === '1 minute');
check('odd number falls back to seconds', erl_report_interval(90) === '90 seconds');

echo "\nkeys\n";
$k = erl_report_key('erl:60:29500000:out:jane@example.com');
check('key is split', is_array($k) && $k['interval'] === 60 && $k['dir'] === 'out' && $k['who'] === 'jane@example.com');
check('incoming key', erl_report_key('erl:3600:497000:in:bob@example.org')['dir'] === 'in');
check('junk key ignored', erl_report_key('something:else') === null);

echo "\nlog lines\n";
$line = '2026-11-24 02:33:00 #123(main) <abc>; lua; email_ratelimit.lua:196: erl DEFER erl:60:29500000:out:jane@example.com (3/2): Rate limit exceeded: not more than 2 message(s) per 60 second(s) allowed (mailbox:jane@example.com)';
$hit = erl_report_parse_line($line);
check('hit parsed', is_array($hit));
check('timestamp kept', $hit['time'] === '2026-11-24 02:33:00');
check('count/limit', $hit['count'] === 3 && $hit['limit'] === 2);
check('who from key', $hit['who'] === 'jane@example.com');
check('direction from key', $hit['dir'] === 'out');
check('scope kept', strpos($hit['scope'], 'Rate limit exceeded') === 0);

check('normal log line ignored', erl_report_parse_line('2026-11-24 02:33:00 #1(main); lua; email_ratelimit.lua:189: erl ok x (1/500)') === null);
check('unrelated line ignored', erl_report_parse_line('rspamd 3.8 starting') === null);

echo "\nhits from a log file\n";
$tmp = tempnam(sys_get_temp_dir(), 'erlreport');
file_put_contents($tmp, "noise\n" . $line . "\n" . $line . "\n");
$hits = erl_report_hits($tmp);
check('two hits found', is_array($hits) && count($hits) === 2);
check('missing log returns null', erl_report_hits($tmp . '.nope') === null);
unlink($tmp);

echo "\ngenerated config\n";
$conf = tempnam(sys_get_temp_dir(), 'erlconf');
file_put_contents($conf, "local settings = {\n  enabled = true,\n  symbol = 'ERL_RATELIMIT',\n  out = { enabled = true, limit = 500, interval = 3600 },\n  in_ = { enabled = false, limit = 0, interval = 3600 },\n}\n");
$c = erl_report_config($conf);
check('config parsed', is_array($c));
check('module enabled', $c['enabled'] === true);
check('outgoing limit', $c['out']['enabled'] === true && $c['out']['limit'] === 500 && $c['out']['interval'] === 3600);
check('incoming off', $c['in']['enabled'] === false && $c['in']['limit'] === 0);
check('missing config returns null', erl_report_config($conf . '.nope') === null);
unlink($conf);

echo "\nwindow arithmetic\n";
$left = erl_report_window_left(3600);
check('window left is inside the interval', $left > 0 && $left <= 3600);

echo "\n" . ($fail === 0 ? "ALL PASSED" : "$fail FAILED") . " ($pass assertions)\n";
exit($fail === 0 ? 0 : 1);

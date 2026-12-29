<?php
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/../source/usr/local/emhttp/plugins/unraid-log-health/include/notify.php';

$entry = fn(string $id, string $attr, string $level, int $seen) => ['id' => $id, 'ids' => [$id], 'rep' => ['attr' => $attr, 'level' => $level, 'rate' => 120.4, 'last_seen' => $seen]];
$on = ['notify_flooding' => true]; $off = ['notify_flooding' => false];
$t = 1000000;

$s = ['ts' => $t, 'groups' => [$entry('a', 'spammy', 'flooding', $t), $entry('b', 'calm', 'noisy', $t), $entry('c', 'stale', 'flooding', $t - 900)]];
$m = lh_flood_message($s, [], $on);
check('a new flood is announced by name and rate', $m !== null && str_contains($m['body'], 'spammy (120 a minute)'), json_encode($m));
check('noisy and earlier floods are not', !str_contains($m['body'], 'calm') && !str_contains($m['body'], 'stale'));

$next = ['ts' => $t + 900, 'groups' => [$entry('a', 'spammy', 'flooding', $t + 900)]];
check('it is not repeated by the next scan', lh_flood_message($next, $s, $on) === null && isset($next['notified']['a']));
$day = ['ts' => $t + 86401, 'groups' => [$entry('a', 'spammy', 'flooding', $t + 86401)]];
check('but is again after a day', lh_flood_message($day, $next, $on) !== null);

$q = ['ts' => $t, 'groups' => [$entry('a', 'spammy', 'flooding', $t)]];
check('nothing when switched off', lh_flood_message($q, [], $off) === null);
$r = ['ts' => $t, 'groups' => [$entry('d', "x\"; rm -rf /\n<b>", 'flooding', $t)]];
$m = lh_flood_message($r, [], $on);
check('names are reduced to plain characters', !preg_match('/["<>;\n]/', $m['body']), $m['body']);

$many = ['ts' => $t, 'groups' => array_map(fn($i) => $entry("m$i", "c$i", 'flooding', $t), range(1, 8))];
$m = lh_flood_message($many, [], $on);
check('many floods are one message', $m['subject'] === '8 things are flooding their logs' && str_contains($m['body'], 'and 3 more'), json_encode($m));

/* the whole scan script: settings off by default, saved, and the notify program really gets the message */
check('off by default', lh_defaults()['notify_flooding'] === false);
[$cfg, $err] = lh_validate_settings(['notify_flooding' => 'true'], lh_defaults());
check('the setting can be switched on', !$err && $cfg['notify_flooding'] === true);
$d = lh_tmpdir();
$log = '';
for ($i = 0; $i < 600; $i++) $log .= '[' . gmdate('d-M-Y H:i:s', time() - 600 + $i) . " UTC] PHP Warning:  boom in /usr/local/emhttp/plugins/loud/x.php on line 1\n";
file_put_contents("$d/phplog", $log);
$cfg['sources']['php']['files'] = ["$d/phplog"];
foreach (['syslog', 'docker', 'plugins'] as $k) $cfg['sources'][$k]['enabled'] = false;
lh_save_config($cfg, "$d/config.json");
file_put_contents("$d/notify", "#!/bin/sh\nprintf '%s|' \"\$@\" >> '$d/sent'\necho >> '$d/sent'\n"); chmod("$d/notify", 0755);
$run = 'LH_CONFIG=' . escapeshellarg("$d/config.json") . ' LH_STATE_DIR=' . escapeshellarg("$d/state") . ' LH_NOTIFY=' . escapeshellarg("$d/notify") . ' php ' . escapeshellarg(__DIR__ . '/../source/usr/local/emhttp/plugins/unraid-log-health/scripts/scan');
exec($run); exec($run);
$sent = (string)@file_get_contents("$d/sent");
check('the scan script notifies once over two scans', substr_count($sent, "\n") === 1 && str_contains($sent, 'loud') && !str_contains($sent, 'boom'), $sent);
lh_rmtree($d);
finish('notify');

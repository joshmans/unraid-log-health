<?php
require_once __DIR__ . '/lib.php';
$inc = __DIR__ . '/../source/usr/local/emhttp/plugins/unraid-log-health/include';
$d = realpath(lh_tmpdir());
foreach (['log', 'docker', 'out', 'state'] as $x) mkdir("$d/$x");
putenv("LH_VARLOG=$d/log"); putenv("LH_DOCKER_ROOT=$d/docker"); putenv('LH_NO_SYSLOG=1'); putenv("LH_STATE_DIR=$d/state"); putenv("LH_CONFIG=$d/config.json");
define('LH_NO_DISPATCH', 1);
require_once "$inc/api.php";

$text = str_repeat("poll failed\n", 5000);
file_put_contents("$d/log/a.log", $text);
file_put_contents("$d/out/secret.log", 'keep me');
symlink("$d/out/secret.log", "$d/log/link.log");
link("$d/out/secret.log", "$d/log/hard.log");
file_put_contents("$d/log/wtmp", 'x');
$id = str_repeat('a', 64);
mkdir("$d/docker/$id");
file_put_contents("$d/docker/$id/$id-json.log", "{}\n");
file_put_contents("$d/docker/$id/config.v2.json", '{"Name":"/web"}');

check('a log and a container log are allowed', lh_action_refusal("$d/log/a.log") === null && lh_action_refusal("$d/docker/$id/$id-json.log") === null);
foreach (["$d/out/secret.log" => 'outside', "$d/log/link.log" => 'a symlink', "$d/log/hard.log" => 'a hard link', "$d/log/wtmp" => 'a binary log',
          "$d/log/../out/secret.log" => 'a climbing path', "$d/docker/$id/config.v2.json" => 'a container setting', "$d/log" => 'a folder', "$d/log/none.log" => 'missing'] as $p => $what) {
    check("refused: $what", lh_action_refusal($p) !== null && isset(lh_action_apply($p, 'truncate')['error']), $p);
}
check('nothing outside was touched', file_get_contents("$d/out/secret.log") === 'keep me');

$plan = lh_action_plan("$d/log/a.log");
check('the plan says the file, size and copy, and changes nothing', $plan['path'] === "$d/log/a.log" && $plan['size'] === strlen($text) && str_ends_with($plan['copy'], '.gz') && filesize("$d/log/a.log") === strlen($text));
$r = lh_action_apply("$d/log/a.log", 'rotate');
clearstatcache();
$copies = lh_action_copies("$d/log/a.log");
check('rotate empties the log and keeps every byte in the copy', isset($r['done']) && filesize("$d/log/a.log") === 0 && count($copies) === 1 && implode('', gzfile("$d/log/{$copies[0]}")) === $text, json_encode($r));
foreach ([1, 2] as $i) { file_put_contents("$d/log/a.log", 'more'); touch("$d/log/a.log.saved-2000010$i-000000.gz"); }
$r = lh_action_apply("$d/log/a.log", 'rotate');
check('three copies: rotate refuses, deletes none and leaves the log', isset($r['error']) && count(lh_action_copies("$d/log/a.log")) === 3 && file_get_contents("$d/log/a.log") === 'more');
$r = lh_action_apply("$d/log/a.log", 'truncate');
clearstatcache();
check('truncate empties it', isset($r['done']) && filesize("$d/log/a.log") === 0);
check('an unknown mode does nothing', isset(lh_action_apply("$d/log/a.log", 'delete')['error']) && is_file("$d/log/a.log"));

/* through the API: ids only */
file_put_contents("$d/log/b.log", 'hello');
file_put_contents(lh_state_path(), json_encode(['ts' => time(), 'spam' => ['0123456789' => ['id' => '0123456789', 'key' => 'log:b', 'level' => 'noisy', 'total' => 5, 'last_ts' => time(), 'path' => "$d/log/b.log"]], 'docker' => ['containers' => ['aaaaaaaaaaaa' => ['name' => 'web', 'level' => null, 'limited' => false]]]]));
check('GET cannot act', lh_handle('act', [], 'GET')[0] === 405);
[$code, $body] = lh_handle('plan', ['type' => 'incident', 'id' => '0123456789']);
check('plan by incident id', $code === 200 && $body['plan']['path'] === "$d/log/b.log");
check('plan by container id', lh_handle('plan', ['type' => 'container', 'id' => 'aaaaaaaaaaaa'])[0] === 200);
check('an id that is not in the scan', lh_handle('plan', ['type' => 'incident', 'id' => 'ffffffffff'])[0] === 404 && lh_handle('plan', ['type' => 'path', 'id' => "$d/out/secret.log"])[0] === 404);
[$code] = lh_handle('act', ['type' => 'incident', 'id' => '0123456789', 'mode' => 'truncate', 'path' => "$d/out/secret.log"]);
check('the confirmed path must be the target', $code === 409 && file_get_contents("$d/log/b.log") === 'hello');
[$code, $body] = lh_handle('act', ['type' => 'incident', 'id' => '0123456789', 'mode' => 'truncate', 'path' => "$d/log/b.log"]);
clearstatcache();
check('confirmed: done and said', $code === 200 && str_starts_with($body['done'], 'Emptied ') && filesize("$d/log/b.log") === 0);
lh_rmtree($d);
finish('actions');

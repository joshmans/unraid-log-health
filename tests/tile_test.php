<?php
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/../source/usr/local/emhttp/plugins/unraid-log-health/include/tile.php';

$d = lh_tmpdir(); putenv("LH_CONFIG=$d/config.json"); putenv("LH_STATE_DIR=$d");
$now = 2000000;
check('on by default, and says when nothing was scanned', str_contains((string)lh_tile($now), 'Not scanned since'));
$e = fn(string $id, string $attr, string $level, int $last) => ['id' => $id, 'key' => "k:$id", 'path' => "/$id", 'attr' => $attr, 'sig' => "msg $id", 'level' => $level, 'rate' => 90.0, 'total' => 500, 'last_ts' => $last];
file_put_contents("$d/state.json", json_encode(['ts' => $now, 'active_minutes' => 30, 'docker' => ['containers' => [['level' => 'large'], ['level' => null]]],
    'spam' => ['a' => $e('a', '<script>x</script>', 'flooding', $now), 'b' => $e('b', 'old-one', 'noisy', $now - 7200), 'c' => $e('c', 'muted-one', 'noisy', $now)]]));
file_put_contents("$d/config.json", json_encode(['muted' => ['c' => ['label' => 'x']]]));
$h = (string)lh_tile($now);
check('counts what is happening now', str_contains($h, '1 flooding') && !str_contains($h, 'noisy'), $h);
check('leaves out muted and old', !str_contains($h, 'muted-one') && !str_contains($h, 'old-one'));
check('names are escaped', !str_contains($h, '<script>') && str_contains($h, '&lt;script&gt;'));
check('counts large Docker logs', str_contains($h, 'Large Docker logs'));
file_put_contents("$d/config.json", json_encode(['tile' => false]));
check('switched off: no tile', lh_tile($now) === null);
[$c, $err] = lh_validate_settings(['tile' => 'false'], lh_defaults());
check('the setting is saved', !$err && $c['tile'] === false);
lh_rmtree($d);
finish('tile');

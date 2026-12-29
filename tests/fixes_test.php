<?php
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/../source/usr/local/emhttp/plugins/unraid-log-health/include/fixes.php';

$d = lh_tmpdir();
foreach (['plg', 'tpl', 'rotate', 'docker'] as $x) mkdir("$d/$x");
putenv("LH_PLG_DIR=$d/plg"); putenv("LH_TEMPLATES=$d/tpl"); putenv("LH_LOGROTATE=$d/rotate");
file_put_contents("$d/plg/spammy.plg", '<?xml version="1.0"?><!DOCTYPE PLUGIN [<!ENTITY u "https://forums.unraid.net/topic/1-spammy">]><PLUGIN name="spammy" support="&u;"></PLUGIN>');
file_put_contents("$d/plg/bad.plg", '<PLUGIN support="javascript:alert(1)"/>');
file_put_contents("$d/tpl/my-plex.xml", '<Container><Name>plex</Name><Support>https://example.org/plex</Support></Container>');
file_put_contents("$d/rotate/sys", "/var/log/syslog /var/log/messages {\n rotate 1\n}\n/var/log/nginx/*.log { }\n");

check('plugin support link, entities expanded', lh_plugin_support('spammy') === 'https://forums.unraid.net/topic/1-spammy');
check('only web links', lh_plugin_support('bad') === null && lh_web_url('file:///etc/passwd') === null);
check('a name with a path is not looked up', lh_plugin_support('../plg/spammy') === null && lh_template_support('a/b') === null);
check('rotation found by name and by pattern', lh_has_rotation('/var/log/syslog') && lh_has_rotation('/var/log/nginx/error.log') && !lh_has_rotation('/var/log/spammy.log'));
$f = lh_fixes(['kind' => 'plain', 'attr' => 'spammy', 'path' => '/var/log/spammy.log']);
check('a plugin log with no rotation: a rule and who to tell', count($f) === 2 && str_contains($f[0]['code'], '/var/log/spammy.log {') && $f[1]['url'] !== null, json_encode($f));
check('no rule for a log already rotated, outside /var/log, or climbing out', lh_rotate_fix('/var/log/syslog') === null && lh_rotate_fix('/mnt/x.log') === null && lh_rotate_fix('/var/log/../etc/x') === null);

$c = ['id1' => ['name' => 'plex', 'limited' => false, 'managed' => 'unraid'], 'id2' => ['name' => 'web', 'limited' => false, 'managed' => 'compose', 'service' => 'web'],
      'id3' => ['name' => 'capped', 'limited' => true, 'managed' => 'unraid']];
$f = lh_fixes(['kind' => 'docker', 'attr' => 'plex'], $c);
check('template container: extra parameters and its support link', str_contains($f[0]['code'], '--log-opt max-size=50m') && str_contains($f[0]['text'], 'Extra Parameters') && $f[1]['url'] === 'https://example.org/plex' && str_contains($f[1]['text'], 'plex’s template'), json_encode($f));
$f = lh_fixes(['kind' => 'docker', 'attr' => 'web'], $c);
check('compose container: a logging block for its service', str_contains($f[0]['code'], "  web:\n    logging:"), json_encode($f));
check('already limited: no limit advice', lh_fixes(['kind' => 'docker', 'attr' => 'capped'], $c) === []);

/* the scan records how each container was made */
$id = str_repeat('c', 64);
mkdir("$d/docker/$id");
file_put_contents("$d/docker/$id/$id-json.log", "x\n");
file_put_contents("$d/docker/$id/config.v2.json", json_encode(['Name' => '/web', 'Config' => ['Labels' => ['com.docker.compose.project' => 'p', 'com.docker.compose.service' => 'web']]]));
$l = lh_docker_logs("$d/docker");
check('compose is recognised', $l[0]['managed'] === 'compose' && $l[0]['service'] === 'web');
lh_rmtree($d);
finish('fixes');

<?php
require_once __DIR__ . '/lib.php';
define('LH_NO_DISPATCH', 1);
require_once __DIR__ . '/../source/usr/local/emhttp/plugins/unraid-log-health/include/api.php';

$d = lh_tmpdir();
putenv('LH_PLUGIN_DIR=' . realpath(__DIR__ . '/../source/usr/local/emhttp/plugins/unraid-log-health'));
putenv("LH_CONFIG=$d/cfg/config.json");                       // so the custom rules file is looked for in $d/cfg
putenv("LH_LOOKOUT_RULES=$d/no-lookout.json");                // Lookout absent unless a test says otherwise

function inc(string $kind, string $attr, string $sig, array $more = []): array {
    return $more + ['id' => substr(md5($kind . $attr . $sig), 0, 10), 'key' => "$kind:$attr", 'kind' => $kind, 'attr' => $attr, 'sig' => $sig,
        'where' => '', 'example' => $sig, 'path' => '/var/log/x.log', 'level' => 'noisy', 'rate' => 10, 'share' => 20, 'total' => 500,
        'first_seen' => 1, 'last_seen' => 2, 'last_ts' => 2, 'peak_rate' => 10];
}
function title(?array $x): string { return $x['title'] ?? '(none)'; }

/* the built-in list is well formed */
$raw = lh_explain_read(lh_explain_builtin_path());
$ids = array_column($raw, 'id');
check('the built-in list is not empty', count($raw) >= 8);
check('every built-in rule is usable', count(lh_explain_rules()) === count($raw));
check('rule ids are unique', count($ids) === count(array_unique($ids)));
foreach ($raw as $r) check("rule {$r['id']} has a title and advice", ($r['title'] ?? '') !== '' && ($r['advice'] ?? '') !== '');

/* real signatures from a real server */
$cases = [
    ['docker', 'lidarr', '[Info] ImportDecisionMaker: Reading file #/#', 'A library scan or import is running'],
    ['docker', 'sonarr', '[Info] DiskScanService: Scanning Matlock', 'A library scan or import is running'],
    ['docker', 'radarr', '[Info] ExistingMetadataImporter: Found # existing metadata files', 'The daily refresh is checking every title'],
    ['docker', 'radarr', '[Info] ExistingExtraFileService: Found # possible extra files, imported # files.', 'The daily refresh is checking every title'],
    ['docker', 'sonarr', '[Info] ExistingSubtitleImporter: Found # existing subtitle files', 'The daily refresh is checking every title'],
    ['docker', 'radarr', '[Info] DiskScanService: Scanning disk for Matlock', 'A library scan or import is running'],
    ['docker', 'Silo', 'time=<time> level=INFO msg="scan queue: progress" scan_id=# library_id=# phase=walking message="Discovering media files" processed_files=# total_files=#', 'Silo is scanning a library folder'],
    ['docker', 'Silo', 'time=<time> level=INFO msg="scanner: discovered files" component=scanner folder_id=# scope="/mnt/user/TVShows/Stargate SG-#/Season #" files=#', 'Silo is scanning a library folder'],
    ['docker', 'Silo', 'time=<time> level=INFO msg="metadata: movie file queue sync" component=scanner folder_id=# scope="/x"', 'Silo is scanning a library folder'],
    ['docker', 'seerr', '<time> [debug][AvailabilitySync]: Failure retrieving the non-#K movie [TMDB ID #] from Plex. {"errorMessage":"connect ECONNREFUSED <ip>"}', 'Seerr cannot get an answer from Plex'],
    ['docker', 'seerr', '<time> [debug][AvailabilitySync]: The non-#K movie [TMDB ID #] still exists. Preventing removal.', 'Debug logging is switched on'],
    ['docker', 'vaultwarden', "[<time>][vaultwarden::api::web::_][WARN] Parameter guard `p: PathBuf` is forwarding: BadStart('.').", 'Something is requesting paths that start with a dot'],
    ['docker', 'socket-proxy-restart', '::ffff:<ip> [<date>:<time>] proxy docker/socket #/#/#/#/# # # - - ---- #/#/#/#/# #/# "GET /containers/json HTTP/#"', 'Access log of a Docker socket proxy'],
    ['docker', 'jellyfin', '[<time>] [INF] [#] Emby.Server.Implementations.IO.LibraryMonitor: movies (/data/movies) will be refreshed.', 'Jellyfin saw files change in a library folder'],
    ['php', 'spammy', 'Warning: Undefined array key 1', 'A plugin reads a value that is not set'],
    ['php', 'spammy', 'Warning: Undefined variable $x', 'A plugin reads a value that is not set'],
    ['php', 'spammy', 'Deprecated: Creation of dynamic property Foo::$bar is deprecated', 'A plugin uses a feature PHP plans to remove'],
    ['docker', 'someapp', '<time> level=debug msg="tick"', 'This looks like debug logging'],
];
foreach ($cases as [$kind, $attr, $sig, $want]) check("$attr: " . substr($sig, 0, 50), title(lh_explain(inc($kind, $attr, $sig))) === $want, 'got ' . title(lh_explain(inc($kind, $attr, $sig))));

/* what must not match */
check('a Silo error is not called a scan', lh_explain(inc('docker', 'Silo', 'time=<time> level=ERROR msg="database is locked"')) === null);
check('the daily-refresh rule needs an arr app', lh_explain(inc('docker', 'mything', '[Info] ExistingMetadataImporter: Found # existing metadata files')) === null);
check('an unrelated message is not explained', lh_explain(inc('docker', 'sonarr', '[Warn] DownloadClient: connection lost')) === null);
check('an app rule needs the app', lh_explain(inc('docker', 'mything', '[Info] DiskScanService: Scanning Matlock')) === null);
check('a php rule does not apply to a container', lh_explain(inc('docker', 'mything', 'Warning: Undefined array key 1')) === null);
check('the more specific Seerr rule wins over the generic debug one', title(lh_explain(inc('docker', 'seerr', '<time> [debug][AvailabilitySync]: Failure retrieving the non-#K show [TMDB ID #] from Plex.'))) === 'Seerr cannot get an answer from Plex');
check('the explanation says where it came from and whether it is harmless', ($x = lh_explain(inc('docker', 'lidarr', '[Info] ImportDecisionMaker: Reading file #/#'))) && $x['source'] === 'Log Health' && $x['harmless'] === true);

/* your own rules come first, and a bad one costs nothing */
mkdir("$d/cfg", 0777, true);
file_put_contents("$d/cfg/custom-explanations.json", json_encode(['rules' => [
    ['id' => 'mine', 'kind' => 'docker', 'app' => '^lidarr$', 'pattern' => 'Reading file', 'title' => 'My note', 'meaning' => 'I know about this.', 'advice' => 'Nothing.'],
    ['id' => 'bad-regex', 'pattern' => '(', 'meaning' => 'never used'],
    ['id' => 'no-meaning', 'pattern' => 'x', 'title' => 'no meaning'],
    ['id' => 'no-matcher', 'meaning' => 'matches everything, so it is refused'],
    ['id' => 'bad-kind', 'kind' => 'carrier-pigeon', 'pattern' => 'x', 'meaning' => 'nope'],
    ['id' => 'ctl', 'pattern' => 'ctltest', 'title' => "T\x07itle", 'meaning' => "line\x1bone", 'advice' => str_repeat('a', 5000)],
    'not even an object',
]]));
$x = lh_explain(inc('docker', 'lidarr', '[Info] ImportDecisionMaker: Reading file #/#'));
check('your rule is used before the built-in one', title($x) === 'My note' && $x['source'] === 'Your rules', title($x));
check('the built-in rule still serves other apps', title(lh_explain(inc('docker', 'sonarr', '[Info] DiskScanService: Scanning Matlock'))) === 'A library scan or import is running');
check('only the usable custom rules were kept', count(lh_explain_rules()) === count($raw) + 2, (string)count(lh_explain_rules()));
$x = lh_explain(inc('docker', 'zzz', 'ctltest'));
check('control characters are removed', $x && $x['title'] === 'Title' && $x['meaning'] === 'lineone');
check('long advice is cut', $x && strlen($x['advice']) <= 900);
file_put_contents("$d/cfg/custom-explanations.json", 'this is not json');
check('a garbage custom file is ignored', title(lh_explain(inc('docker', 'sonarr', '[Info] DiskScanService: Scanning Matlock'))) === 'A library scan or import is running');
unlink("$d/cfg/custom-explanations.json");

/* Lookout, read where it is */
putenv('LH_LOOKOUT_RULES=' . lh_fixture('lookout-rules.json'));
$sys = inc('syslog', 'kernel', 'e1000e: eth0 NIC Link is Down', ['example' => 'e1000e: eth0 NIC Link is Down']);
$x = lh_explain($sys);
check('a system log incident is explained from Lookout', $x && $x['title'] === 'Network link went down' && $x['source'] === 'Lookout', title($x));
check('what Lookout says is passed on', $x && str_contains($x['meaning'], 'cable') && str_contains($x['advice'], 'switch port'));
check('a container log is never given a Lookout explanation', lh_explain(inc('docker', 'x', 'kernel: NIC Link is Down')) === null);
check('a rule for another log source does not match the system log', lh_explain(inc('syslog', 'dockerd', 'x', ['example' => 'context deadline exceeded'])) === null);
$dk = inc('plain', 'docker.log', 'time="<time>" level=error msg="context deadline exceeded"', ['path' => '/var/log/docker.log', 'example' => 'time="x" level=error msg="context deadline exceeded"']);
check('the Docker daemon log matches the rules for it', title(lh_explain($dk)) === 'Docker daemon timed out');
check('a rule with no log sources applies to the system log', title(lh_explain(inc('syslog', 'x', 'y', ['example' => 'the device offline now']))) === 'Excluded when harmless');
check('exclude_pattern is honoured', lh_explain(inc('syslog', 'x', 'y', ['example' => 'device offline test-only'])) === null);
check('the built-in list is tried before Lookout', title(lh_explain(inc('syslog', 'kernel', 'Warning: Undefined array key 1', ['kind' => 'php']))) !== 'Network link went down');
putenv("LH_LOOKOUT_RULES=$d/no-lookout.json");
check('without Lookout the same incident has no explanation', lh_explain($sys) === null);

/* the API adds the explanation to each group, and does not store it */
$spam = [];
foreach ([inc('docker', 'lidarr', '[Info] ImportDecisionMaker: Reading file #/#', ['total' => 900]), inc('docker', 'mystery', 'something odd happens #', ['total' => 400])] as $i) $spam[$i['id']] = $i;
$vis = lh_visible_state(['ts' => 100, 'active_minutes' => 30, 'spam' => $spam, 'groups' => [], 'files' => []], lh_load_config());
$byAttr = []; foreach ($vis['groups'] as $g) $byAttr[$g['rep']['attr']] = $g;
check('a group with a matching rule carries the explanation', isset($byAttr['lidarr']['explain']) && $byAttr['lidarr']['explain']['harmless'] === true);
check('a group without one carries none', !isset($byAttr['mystery']['explain']));
check('the stored incident is unchanged', !isset($spam[array_key_first($spam)]['explain']));

lh_rmtree($d);
finish('explain');

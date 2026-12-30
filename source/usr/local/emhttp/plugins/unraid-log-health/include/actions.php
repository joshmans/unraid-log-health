<?php
/* The only two things this plugin ever does to a log, each only when the user confirms it:
 *   truncate  empty the file (what was in it is lost)
 *   rotate    save a compressed copy beside it, check the copy, then empty the file
 *
 * Safeguards: the page sends an id from the last scan, never a path; the file must be a plain file (no links) under
 * /var/log or a container's own log under Docker's folder; the path the user saw must still be the one acted on. */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/docker.php';

const LH_ACTION_KEEP = 3;                    // saved copies per log before rotate refuses; none are deleted for you
const LH_ACTION_BINARY = ['wtmp', 'btmp', 'lastlog', 'faillog'];

function lh_varlog_dir(): string   { return rtrim(getenv('LH_VARLOG') ?: '/var/log', '/'); }
function lh_docker_root(): string  { return rtrim(getenv('LH_DOCKER_ROOT') ?: '/var/lib/docker/containers', '/'); }

/** Null when the file may be truncated or rotated, else the reason it may not. */
function lh_action_refusal(string $path): ?string {
    clearstatcache(true, $path);
    $st = @lstat($path);
    if (!$st) return 'The file is not there any more.';
    if (($st['mode'] & 0170000) !== 0100000 || $st['nlink'] !== 1 || realpath($path) !== $path) return 'Only a plain file can be changed, not a link.';
    $log = realpath(lh_varlog_dir());
    if ($log !== false && str_starts_with($path, "$log/")) {
        if (in_array(basename($path), LH_ACTION_BINARY, true) || preg_match('/\.(gz|zip|xz|bz2|journal)$/i', $path)) return 'This is not a text log.';
        return null;
    }
    $docker = realpath(lh_docker_root());
    if ($docker !== false && preg_match('~\A' . preg_quote($docker, '~') . '/([0-9a-f]{64})/\1-json\.log\z~', $path)) return null;
    return 'Only files under /var/log and Docker’s container logs can be changed.';
}

/** The log an id from the last scan stands for. $type is "incident" or "container". @return array ['path'] or ['error'] */
function lh_action_target(array $state, string $type, string $id): array {
    if ($type === 'incident' && preg_match('/\A[0-9a-f]{10}\z/', $id) && isset($state['spam'][$id]['path'])) return ['path' => (string)$state['spam'][$id]['path']];
    if ($type === 'container' && isset($state['docker']['containers'][$id])) {
        foreach (lh_docker_logs(lh_docker_root()) as $d) if ($d['id'] === $id) return ['path' => $d['path']];
    }
    return ['error' => 'That log is not in the last scan. Scan again.'];
}

function lh_action_copies(string $path): array {
    $dir = dirname($path);
    $pre = basename($path) . '.saved-';
    return array_values(array_filter(@scandir($dir) ?: [], fn($n) => str_starts_with($n, $pre) && str_ends_with($n, '.gz')));
}

/** What the user is shown before anything happens. */
function lh_action_plan(string $path): array {
    if ($why = lh_action_refusal($path)) return ['error' => $why];
    $size = (int)filesize($path);
    $copies = count(lh_action_copies($path));
    $free = (float)@disk_free_space(dirname($path));
    $no = null;
    if ($copies >= LH_ACTION_KEEP) $no = "There are already $copies saved copies beside it. Delete one first.";
    elseif ($free < $size / 4 + 8388608) $no = 'There is not enough free space beside it for a copy.';
    return ['path' => $path, 'size' => $size, 'copies' => $copies, 'copy' => $path . '.saved-' . date('Ymd-His') . '.gz', 'no_rotate' => $no];
}

/** Writes a gzip copy of everything in $in to a new file and reads it back. Returns the bytes copied, or null (and no file is left). */
function lh_action_copy($in, string $dest, int $limit): ?int {
    $out = @fopen($dest, 'xb');                          // never over an existing file
    if (!$out) return null;
    @chmod($dest, 0600);
    $z = deflate_init(ZLIB_ENCODING_GZIP);
    $hash = hash_init('sha256');
    $n = 0;
    $ok = true;
    while ($ok && $n < $limit && ($c = fread($in, 1048576)) !== false && $c !== '') {
        $n += strlen($c);
        hash_update($hash, $c);
        $d = deflate_add($z, $c, ZLIB_NO_FLUSH);
        $ok = $d !== false && fwrite($out, $d) === strlen($d);
    }
    if ($ok) { $d = deflate_add($z, '', ZLIB_FINISH); $ok = fwrite($out, $d) === strlen($d) && fflush($out); }
    $ok = fclose($out) && $ok;
    if ($ok) {                                           // read it back before anything is emptied
        $check = hash_init('sha256');
        $g = gzopen($dest, 'rb');
        while ($g && !gzeof($g) && ($c = gzread($g, 1048576)) !== false && $c !== '') hash_update($check, $c);
        $ok = $g && gzclose($g) && hash_final($check) === hash_final($hash);
    }
    if (!$ok) { @unlink($dest); return null; }
    return $n;
}

/** @return array ['done' => message] or ['error' => why]. Nothing is emptied unless every step before it worked. */
function lh_action_apply(string $path, string $mode): array {
    if ($mode !== 'truncate' && $mode !== 'rotate') return ['error' => 'Unknown action.'];
    $plan = lh_action_plan($path);
    if (isset($plan['error'])) return $plan;
    if ($mode === 'rotate' && $plan['no_rotate']) return ['error' => $plan['no_rotate']];
    $h = @fopen($path, 'r+b');
    if (!$h) return ['error' => 'Could not open the file.'];
    try {
        $now = @lstat($path);
        $open = fstat($h);
        if (!$now || $now['ino'] !== $open['ino'] || $now['dev'] !== $open['dev']) return ['error' => 'The file changed while it was being opened. Try again.'];
        if (!flock($h, LOCK_EX | LOCK_NB)) return ['error' => 'Another action is running on this log.'];
        $kept = '';
        if ($mode === 'rotate') {
            // a log still being written can grow while it is read; the limit stops that going on for ever
            if (lh_action_copy($h, $plan['copy'], $open['size'] * 2 + 16777216) === null) return ['error' => 'The copy could not be written and checked, so the log was left alone.'];
            $kept = ' A copy is at ' . $plan['copy'] . '.';
        }
        if (!ftruncate($h, 0)) return ['error' => 'The file could not be emptied.' . $kept];
    } finally {
        fclose($h);
    }
    $msg = ($mode === 'rotate' ? 'Rotated ' : 'Emptied ') . $path . ' (was ' . number_format($plan['size']) . ' bytes).' . $kept;
    if (!getenv('LH_NO_SYSLOG') && openlog('unraid-log-health', 0, LOG_USER)) { syslog(LOG_NOTICE, $msg); closelog(); }
    return ['done' => $msg];
}

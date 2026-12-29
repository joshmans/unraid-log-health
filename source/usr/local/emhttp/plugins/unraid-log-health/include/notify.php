<?php
/* An Unraid notification when something starts flooding. One message per scan, and the same signature is not
 * announced again for a day. The message names who is flooding and how fast, never a line from the log: logs can
 * hold passwords and tokens, and a notification may leave the server by mail or push. */

require_once __DIR__ . '/scan.php';

const LH_RENOTIFY_SECONDS = 86400;

/** Names come out of logs and container names: keep only plain characters. */
function lh_plain_name(string $s): string { return substr(trim(preg_replace('/[^A-Za-z0-9 ._\/-]+/', '', $s)), 0, 60) ?: 'unknown'; }

/**
 * Records in $state['notified'] what has been announced and returns the message for what is new, or null.
 * The record is carried from $prev even while notifications are off, so switching them off and on does not repeat.
 */
function lh_flood_message(array &$state, array $prev, array $cfg): ?array {
    $now = $state['ts'];
    $seen = array_filter($prev['notified'] ?? [], fn($t) => $t > $now - LH_RENOTIFY_SECONDS);
    $new = [];
    if ($cfg['notify_flooding']) {
        foreach ($state['groups'] ?? [] as $g) {
            $e = $g['rep'];
            if ($e['level'] !== 'flooding' || $e['last_seen'] !== $now) continue;   // only what this scan found flooding
            if (array_intersect($g['ids'], array_keys($seen))) continue;
            foreach ($g['ids'] as $id) $seen[$id] = $now;
            $new[] = lh_plain_name($e['attr']) . ' (' . round($e['rate']) . ' a minute)';
        }
    }
    $state['notified'] = $seen;
    if (!$new) return null;
    $more = count($new) - 5;
    return [
        'subject' => count($new) === 1 ? 'Something is flooding its log' : count($new) . ' things are flooding their logs',
        'body'    => implode(', ', array_slice($new, 0, 5)) . ($more > 0 ? " and $more more" : '') . '. See Tools, Log Health.',
    ];
}

function lh_send_notification(array $m): void {
    $bin = getenv('LH_NOTIFY') ?: '/usr/local/emhttp/webGui/scripts/notify';
    if (!is_executable($bin)) return;
    exec(escapeshellarg($bin) . ' -e ' . escapeshellarg('Log Health') . ' -s ' . escapeshellarg($m['subject'])
        . ' -d ' . escapeshellarg($m['body']) . ' -i ' . escapeshellarg('warning') . ' -l ' . escapeshellarg('/Tools/LogHealth') . ' >/dev/null 2>&1');
}

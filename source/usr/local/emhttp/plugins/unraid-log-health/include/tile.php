<?php
/* The Dashboard tile, built from the last scan in RAM. Reads no log. */
require_once __DIR__ . '/scan.php';

function lh_tile_box(string $title, string $icon, string $url, string $summary, array $rows, string $foot): string {
    $h = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $body = '';
    foreach ($rows as [$left, $right, $hot]) {
        $body .= '<div style="display:flex;justify-content:space-between;gap:12px;margin:2px 0">'
              . '<span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' . $h($left) . '</span>'
              . '<span style="white-space:nowrap' . ($hot ? ';color:#e22828;font-weight:bold' : ';opacity:.75') . '">' . $h($right) . '</span></div>';
    }
    return '<tbody title="' . $h($title) . '"><tr><td><i class="fa fa-' . $h($icon) . ' f32"></i>'
         . '<div class="section">' . $h($title) . '<br><span>' . $h($summary) . '</span><br><br></div>'
         . '<a href="' . $h($url) . '" title="Open ' . $h($title) . '"><i class="fa fa-fw fa-external-link control"></i></a></td></tr>'
         . '<tr><td>' . $body . ($foot !== '' ? '<div style="opacity:.6;margin-top:4px">' . $h($foot) . '</div>' : '') . '</td></tr></tbody>';
}

/** The tile's HTML, or null when it is switched off. */
function lh_tile(?int $now = null): ?string {
    $cfg = lh_load_config();
    if (!$cfg['tile']) return null;
    $now ??= time();
    $state = json_decode((string)@file_get_contents(lh_state_path()), true);
    $box = fn(string $summary, array $rows = [], string $foot = '') => lh_tile_box('Log Health', 'heartbeat', '/Tools/LogHealth', $summary, $rows, $foot);
    if (!is_array($state) || !isset($state['ts'])) return $box('Not scanned since the server started');

    $spam = array_diff_key($state['spam'] ?? [], $cfg['muted']);
    $active = $state['active_minutes'] ?? 30;
    $current = array_values(array_filter(lh_group($spam, 'total', $now, $active), fn($g) => ($g['rep']['last_ts'] ?? 0) >= $now - $active * 60));
    $n = array_count_values(array_map(fn($g) => $g['rep']['level'], $current));
    $words = [];
    foreach (['flooding', 'noisy', 'chatty'] as $level) if (!empty($n[$level])) $words[] = $n[$level] . ' ' . $level;
    $rows = [];
    foreach (array_slice($current, 0, 4) as $g) {
        $e = $g['rep'];
        $rows[] = [(string)$e['attr'], round($e['rate']) . ' a minute', $e['level'] === 'flooding'];
    }
    if (count($current) > 4) $rows[] = ['and ' . (count($current) - 4) . ' more', '', false];
    $big = count(array_filter($state['docker']['containers'] ?? [], fn($c) => $c['level'] !== null));
    if ($big) $rows[] = ['Large Docker logs', (string)$big, false];
    return $box($words ? implode(', ', $words) : 'Nothing is spamming', $rows, 'Scanned ' . date('g:i A', $state['ts']));
}

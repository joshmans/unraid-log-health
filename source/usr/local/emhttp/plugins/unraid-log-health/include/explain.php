<?php
/* "Explain this": what a flagged message usually means and what to do about it.
 *
 * Three lists are tried in this order, and the first rule that matches wins:
 *   1. yours:     <settings folder>/custom-explanations.json, same format as the built-in file
 *   2. built-in:  data/explain.json
 *   3. Lookout:   the rules file of the Lookout plugin, if it is installed (system log and Docker/libvirt daemon logs only).
 *                 It is read where it is and never copied.
 *
 * A rule is {"id", "kind"?, "app"?, "pattern"?, "title", "meaning", "advice", "harmless"?}. It matches an incident when every
 * field it has matches: `kind` is php, syslog, docker or plain (a string or a list), `app` is a regular expression for the
 * container, program or plugin name, and `pattern` is a regular expression for the message's signature (the text with times,
 * ids, addresses and numbers replaced, as the page shows it). Regular expressions are case-insensitive. A rule that is
 * malformed or whose expression does not compile is skipped, so one bad rule never costs the others.
 *
 * Nothing is stored: the page asks for the explanation each time, so a changed list or a newly installed Lookout takes
 * effect at once, without a new scan. */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/schedule.php';
require_once __DIR__ . '/signature.php';

const LH_EXPLAIN_MAX_FILE = 1048576;     // a rules file larger than this is not read
const LH_EXPLAIN_MAX_PATTERN = 1000;

function lh_explain_builtin_path(): string { return lh_plugin_dir() . '/data/explain.json'; }
function lh_explain_custom_path(): string { return getenv('LH_CUSTOM_EXPLAIN') ?: dirname(lh_config_path()) . '/custom-explanations.json'; }
function lh_lookout_path(): string { return getenv('LH_LOOKOUT_RULES') ?: '/usr/local/share/unraid-lookout/rules.json'; }

/** A regular expression as the delimited, case-insensitive pattern PHP wants, or null if it is too long or does not compile. */
function lh_explain_re(string $p): ?string {
    if ($p === '' || strlen($p) > LH_EXPLAIN_MAX_PATTERN) return null;
    $re = '~' . str_replace('~', '\~', $p) . '~i';
    return @preg_match($re, '') === false ? null : $re;
}

/** @return array the "rules" list of a JSON file, or [] when the file is missing, too large or not what it should be */
function lh_explain_read(string $path): array {
    if (!is_file($path) || filesize($path) > LH_EXPLAIN_MAX_FILE) return [];
    $j = json_decode((string)file_get_contents($path), true);
    $rules = is_array($j) ? ($j['rules'] ?? null) : null;
    return is_array($rules) ? array_values(array_filter($rules, 'is_array')) : [];
}

/** Keeps text a person can read: no control characters, bounded length. */
function lh_explain_text($v, int $max): string {
    return lh_cut(trim((string)preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', is_string($v) ? $v : '')), $max);
}

/** One of this plugin's own rules, with its expressions compiled, or null if it is unusable. */
function lh_explain_prepare(array $r): ?array {
    $meaning = lh_explain_text($r['meaning'] ?? '', 700);
    if ($meaning === '' || (!isset($r['pattern']) && !isset($r['app']))) return null;
    $out = ['title' => lh_explain_text($r['title'] ?? '', 120), 'meaning' => $meaning, 'advice' => lh_explain_text($r['advice'] ?? '', 900), 'harmless' => ($r['harmless'] ?? false) === true];
    foreach (['pattern', 'app'] as $f) {
        if (!isset($r[$f])) { $out[$f] = null; continue; }
        $out[$f] = is_string($r[$f]) ? lh_explain_re($r[$f]) : null;
        if ($out[$f] === null) return null;
    }
    $kinds = isset($r['kind']) ? (array)$r['kind'] : null;
    if ($kinds !== null && array_diff($kinds, ['php', 'syslog', 'docker', 'plain'])) return null;
    $out['kind'] = $kinds;
    return $out;
}

/** The prepared rules of this plugin (yours first, then built-in), each tagged with where it came from. */
function lh_explain_rules(): array {
    static $cache = null;
    // keyed on the files' paths and stamps, so an edited list is read again even within one process
    $key = '';
    foreach ([lh_explain_custom_path(), lh_explain_builtin_path()] as $f) $key .= $f . ':' . (@filemtime($f) ?: 0) . ':' . (@filesize($f) ?: 0) . '|';
    if ($cache !== null && $cache[0] === $key) return $cache[1];
    $all = [];
    foreach ([[lh_explain_custom_path(), 'Your rules'], [lh_explain_builtin_path(), 'Log Health']] as [$path, $source]) {
        foreach (lh_explain_read($path) as $r) {
            $p = lh_explain_prepare($r);
            if ($p !== null) $all[] = $p + ['source' => $source];
        }
    }
    $cache = [$key, $all];
    return $all;
}

function lh_explain_matches(array $r, array $inc): bool {
    if ($r['kind'] !== null && !in_array($inc['kind'] ?? '', $r['kind'], true)) return false;
    if ($r['app'] !== null && !preg_match($r['app'], (string)($inc['attr'] ?? ''))) return false;
    if ($r['pattern'] !== null && !preg_match($r['pattern'], (string)($inc['sig'] ?? ''))) return false;
    return true;
}

/** Lookout's rules file, read where it lives; rules are filtered the way Lookout would. Only what the system log and the daemon logs say. */
function lh_explain_lookout(array $inc): ?array {
    $kind = $inc['kind'] ?? '';
    if ($kind === 'syslog') {
        $src = 'syslog';
        $text = ($inc['attr'] ?? '') . ': ' . ($inc['example'] ?? '');     // Lookout's patterns are written for "program: message"
    } elseif ($kind === 'plain') {
        $base = basename((string)($inc['path'] ?? ''));
        $src = $base === 'docker.log' ? 'docker' : (str_contains((string)($inc['path'] ?? ''), 'libvirt') ? 'libvirt' : null);
        $text = (string)($inc['example'] ?? '');
    } else {
        return null;
    }
    if ($src === null) return null;
    foreach (lh_explain_read(lh_lookout_path()) as $r) {
        $pat = is_string($r['pattern'] ?? null) ? lh_explain_re($r['pattern']) : null;
        $desc = lh_explain_text($r['description'] ?? '', 700);
        if ($pat === null || $desc === '') continue;
        if (is_array($r['log_sources'] ?? null) && !in_array($src, $r['log_sources'], true)) continue;
        if (!preg_match($pat, $text)) continue;
        if (is_string($r['exclude_pattern'] ?? null) && ($ex = lh_explain_re($r['exclude_pattern'])) !== null && preg_match($ex, $text)) continue;
        return ['title' => lh_explain_text($r['name'] ?? '', 120), 'meaning' => $desc, 'advice' => lh_explain_text($r['recommendation'] ?? '', 900), 'harmless' => false, 'source' => 'Lookout'];
    }
    return null;
}

/** The explanation for one incident (an entry of state.json's `spam`), or null when no rule matches it. */
function lh_explain(array $inc): ?array {
    foreach (lh_explain_rules() as $r) {
        if (lh_explain_matches($r, $inc)) return ['title' => $r['title'], 'meaning' => $r['meaning'], 'advice' => $r['advice'], 'harmless' => $r['harmless'], 'source' => $r['source']];
    }
    return lh_explain_lookout($inc);
}

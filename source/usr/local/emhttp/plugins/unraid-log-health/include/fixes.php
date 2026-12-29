<?php
/* Suggestions for an incident or a large Docker log: how to cap it, a rotation rule, and who to tell.
 * Text to copy only; nothing here changes anything. Worked out when the page asks, never stored. */

require_once __DIR__ . '/docker.php';

function lh_plg_dir(): string       { return rtrim(getenv('LH_PLG_DIR') ?: '/var/log/plugins', '/'); }
function lh_templates_dir(): string { return rtrim(getenv('LH_TEMPLATES') ?: '/boot/config/plugins/dockerMan/templates-user', '/'); }
function lh_logrotate_dir(): string { return rtrim(getenv('LH_LOGROTATE') ?: '/etc/logrotate.d', '/'); }

/** A link worth showing: http(s) only, no spaces or quotes. */
function lh_web_url($u): ?string {
    $u = trim((string)$u);
    return preg_match('~\Ahttps?://[^\s"\'<>]{3,400}\z~', $u) ? $u : null;
}

function lh_xml(string $file): ?SimpleXMLElement {
    if (!is_file($file) || filesize($file) > 1048576) return null;
    $prev = libxml_use_internal_errors(true);
    $x = simplexml_load_file($file, 'SimpleXMLElement', LIBXML_NOENT | LIBXML_NONET);     // .plg files use entities
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    return $x === false ? null : $x;
}

/** The support page a plugin names in its .plg, or null. $name is the plugin's folder name. */
function lh_plugin_support(string $name): ?string {
    if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._ -]{0,100}\z/', $name)) return null;
    $x = lh_xml(lh_plg_dir() . "/$name.plg");
    return $x ? lh_web_url($x['support']) : null;
}

/** The support or project page in a container's Unraid template, or null. */
function lh_template_support(string $name): ?string {
    if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._ -]{0,100}\z/', $name)) return null;
    $x = lh_xml(lh_templates_dir() . "/my-$name.xml");
    return $x ? (lh_web_url($x->Support) ?? lh_web_url($x->Project)) : null;
}

/** How to cap one container's log, for the way that container was made. */
function lh_limit_fix(array $c): array {
    $name = (string)($c['name'] ?? '');
    $note = ' The container is recreated, which empties its current log.';
    if (($c['managed'] ?? '') === 'compose') {
        $svc = preg_match('/\A[A-Za-z0-9._-]{1,100}\z/', (string)($c['service'] ?? '')) ? $c['service'] : 'your-service';
        return ['title' => 'Cap this container’s log (Compose)', 'text' => 'Add this to the service in its compose file, then bring the stack up again.' . $note,
                'code' => "services:\n  $svc:\n    logging:\n      driver: json-file\n      options:\n        max-size: \"50m\"\n        max-file: \"3\""];
    }
    if (($c['managed'] ?? '') === 'unraid') {
        return ['title' => 'Cap this container’s log', 'text' => "Docker tab, $name, Edit. Turn on Advanced View, add this to Extra Parameters and press Apply." . $note,
                'code' => '--log-opt max-size=50m --log-opt max-file=3'];
    }
    return ['title' => 'Cap this container’s log', 'text' => 'Recreate the container with these options, or set a default for all containers under Settings, Docker (log rotation).' . $note,
            'code' => '--log-opt max-size=50m --log-opt max-file=3'];
}

/** Whether any logrotate rule mentions the file, directly or by a pattern. */
function lh_has_rotation(string $path): bool {
    foreach (glob(lh_logrotate_dir() . '/*') ?: [] as $f) {
        if (!is_file($f) || filesize($f) > 262144) continue;
        preg_match_all('~(?<![^\s"{])(/[^\s"{}]+)~', (string)file_get_contents($f), $m);
        foreach ($m[1] as $pat) if ($pat === $path || fnmatch($pat, $path, FNM_PATHNAME)) return true;
    }
    return false;
}

function lh_rotate_fix(string $path): ?array {
    if (!preg_match('~\A/var/log/[A-Za-z0-9._/-]{1,150}\z~', $path) || str_contains($path, '..') || lh_has_rotation($path)) return null;
    $name = preg_replace('/\.log$/', '', basename($path));
    return ['title' => 'Nothing rotates this log', 'text' => "Save this as /etc/logrotate.d/$name. Unraid keeps /etc in memory, so to keep it, store a copy on the flash drive and copy it back from /boot/config/go.",
            'code' => "$path {\n    size 10M\n    rotate 2\n    compress\n    missingok\n    notifempty\n    copytruncate\n}"];
}

/** Suggestions for one incident. $containers is the scan's Docker report, keyed by id. */
function lh_fixes(array $inc, array $containers = []): array {
    $out = [];
    $attr = (string)($inc['attr'] ?? ''); $kind = $inc['kind'] ?? ''; $path = (string)($inc['path'] ?? '');
    $support = null;
    if ($kind === 'docker') {
        foreach ($containers as $c) if (($c['name'] ?? '') === $attr) {
            if (empty($c['limited'])) $out[] = lh_limit_fix($c);
            break;
        }
        if ($u = lh_template_support($attr)) $support = ['title' => 'Who to tell', 'text' => "Support page from {$attr}’s template.", 'url' => $u];
    } else {
        if ($kind === 'plain' && ($r = lh_rotate_fix($path))) $out[] = $r;
        if (($kind === 'php' || $kind === 'plain') && ($u = lh_plugin_support($attr))) $support = ['title' => 'Who to tell', 'text' => "Support page of the $attr plugin.", 'url' => $u];
    }
    if ($support) $out[] = $support;
    return $out;
}

<?php

declare(strict_types=1);

/**
 * Pure helpers for the worktree manager.
 *
 * Nothing in this file performs privileged writes or restarts Apache; that is
 * the job of bin/worktree-apply. Functions here are kept side-effect free where
 * possible so tests.php can exercise them directly.
 */

const APACHE_TARGET_CONF = '/opt/lampp/etc/extra/httpd-worktrees.conf';
const APACHE_HTTPD_CONF = '/opt/lampp/etc/httpd.conf';
const APPLY_HELPER = '/usr/local/bin/worktree-apply';
const PORT_RANGE_START = 8081;
const PORT_RANGE_END = 8199;

/**
 * Turn a worktree name into a slug usable as an id, ServerName and log filename.
 */
function wm_slug(string $name): string
{
    $slug = strtolower($name);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';

    return trim($slug, '-');
}

/**
 * Parse `git worktree list --porcelain` output.
 *
 * @return list<array{path: string, branch: string, name: string}>
 */
function wm_parse_worktrees(string $porcelain): array
{
    $worktrees = [];
    $current = [];

    foreach (explode("\n", $porcelain) as $line) {
        $line = rtrim($line, "\r");

        if ($line === '') {
            if (isset($current['path'])) {
                $worktrees[] = $current;
            }
            $current = [];

            continue;
        }

        if (str_starts_with($line, 'worktree ')) {
            $current['path'] = substr($line, 9);
            $current['name'] = basename($current['path']);
            $current['branch'] = '';
        } elseif (str_starts_with($line, 'branch ')) {
            $current['branch'] = preg_replace('#^refs/heads/#', '', substr($line, 7)) ?? '';
        } elseif ($line === 'detached') {
            $current['branch'] = '(detached)';
        }
    }

    if (isset($current['path'])) {
        $worktrees[] = $current;
    }

    return $worktrees;
}

/**
 * Build the complete Apache config the app owns: Listen directives first, then
 * one VirtualHost per service. Regenerated in full on every apply.
 *
 * Stopped services are omitted entirely — they keep their entry in services.json
 * so the port stays reserved and the service can be started again, but Apache
 * neither binds the port nor serves the vhost.
 *
 * @param  list<array{id: string, name: string, path: string, port: int, enabled?: bool}>  $services
 */
function wm_generate_config(array $services): string
{
    $out = "# Managed by worktree-manager. DO NOT EDIT BY HAND.\n";
    $out .= "# Regenerated in full on every apply; manual changes are lost.\n";
    $out .= "# Listen directives live here too, so httpd.conf must not repeat them.\n\n";

    $stopped = array_values(array_filter(
        $services,
        static fn (array $s): bool => ($s['enabled'] ?? true) === false
    ));

    $services = array_values(array_filter(
        $services,
        static fn (array $s): bool => ($s['enabled'] ?? true) !== false
    ));

    foreach ($stopped as $service) {
        $out .= sprintf("# %s is stopped (port %d reserved, not bound).\n", $service['name'], $service['port']);
    }
    if ($stopped !== []) {
        $out .= "\n";
    }

    if ($services === []) {
        return $out."# No running worktree services.\n";
    }

    usort($services, static fn (array $a, array $b): int => $a['port'] <=> $b['port']);

    foreach ($services as $service) {
        $out .= 'Listen '.$service['port']."\n";
    }
    $out .= "\n";

    foreach ($services as $service) {
        $docRoot = rtrim($service['path'], '/').'/public';
        $id = $service['id'];

        $out .= sprintf("# %s -> port %d\n", $service['name'], $service['port']);
        $out .= sprintf("<VirtualHost *:%d>\n", $service['port']);
        $out .= "    ServerAdmin webmaster@localhost\n";
        $out .= sprintf("    DocumentRoot \"%s\"\n", $docRoot);
        $out .= sprintf("    ServerName worktree-%s.local\n", $id);
        $out .= sprintf("    ErrorLog \"logs/worktree-%s-error_log\"\n", $id);
        $out .= sprintf("    CustomLog \"logs/worktree-%s-access_log\" common\n", $id);
        $out .= "\n";
        $out .= sprintf("    <Directory \"%s\">\n", $docRoot);
        $out .= "        Options Indexes FollowSymLinks\n";
        $out .= "        AllowOverride All\n";
        $out .= "        Require all granted\n";
        $out .= "    </Directory>\n";
        $out .= "</VirtualHost>\n\n";
    }

    return $out;
}

/**
 * Import services from an existing hand-written httpd-worktrees.conf so first
 * run does not lose the current setup.
 *
 * @return list<array{id: string, name: string, path: string, port: int}>
 */
function wm_import_config(string $conf): array
{
    $services = [];

    if (! preg_match_all('/<VirtualHost\s+\*:(\d+)>(.*?)<\/VirtualHost>/s', $conf, $matches, PREG_SET_ORDER)) {
        return [];
    }

    foreach ($matches as $match) {
        $port = (int) $match[1];
        $body = $match[2];

        if (! preg_match('/DocumentRoot\s+"?([^"\n]+)"?/', $body, $docMatch)) {
            continue;
        }

        $path = rtrim(trim($docMatch[1]), '/');
        $path = preg_replace('#/public$#', '', $path) ?? $path;
        $name = basename($path);

        $services[] = [
            'id' => wm_slug($name),
            'name' => $name,
            'path' => $path,
            'port' => $port,
            'enabled' => true,
        ];
    }

    return $services;
}

/**
 * Lowest unused port in range, skipping ports taken by existing services.
 *
 * @param  list<array{port: int, ...}>  $services
 */
function wm_next_free_port(array $services, int $start = PORT_RANGE_START): int
{
    $taken = array_column($services, 'port');

    for ($port = $start; $port <= PORT_RANGE_END; $port++) {
        if (! in_array($port, $taken, true)) {
            return $port;
        }
    }

    throw new RuntimeException('No free port in range '.PORT_RANGE_START.'-'.PORT_RANGE_END);
}

/**
 * Rewrite APP_URL in a .env body, preserving surrounding lines.
 *
 * Only an active (uncommented) APP_URL line is replaced. When none exists the
 * setting is appended so the worktree still ends up correct.
 */
function wm_rewrite_app_url(string $env, string $url): string
{
    $replacement = 'APP_URL="'.$url.'"';
    $pattern = '/^APP_URL=.*$/m';

    if (preg_match($pattern, $env)) {
        return preg_replace($pattern, $replacement, $env, 1) ?? $env;
    }

    return rtrim($env, "\n")."\n".$replacement."\n";
}

/**
 * Validate one service against its siblings.
 *
 * @param  array{id?: string, name?: string, path?: string, port?: int}  $service
 * @param  list<array{id: string, name: string, path: string, port: int}>  $others
 * @return list<string> Human-readable errors; empty means valid.
 */
function wm_validate(array $service, array $others): array
{
    $errors = [];

    $name = trim((string) ($service['name'] ?? ''));
    if ($name === '') {
        $errors[] = 'Name is required.';
    } elseif (wm_slug($name) === '') {
        $errors[] = 'Name must contain at least one letter or digit.';
    }

    $port = (int) ($service['port'] ?? 0);
    if ($port < PORT_RANGE_START || $port > PORT_RANGE_END) {
        $errors[] = sprintf('Port must be between %d and %d.', PORT_RANGE_START, PORT_RANGE_END);
    }

    foreach ($others as $other) {
        if ($other['port'] === $port) {
            $errors[] = sprintf('Port %d is already used by "%s".', $port, $other['name']);
        }
        if (wm_slug($name) !== '' && $other['id'] === wm_slug($name)) {
            $errors[] = sprintf('A service named "%s" already exists.', $other['name']);
        }
    }

    $path = rtrim(trim((string) ($service['path'] ?? '')), '/');
    if ($path === '') {
        $errors[] = 'Path is required.';
    } elseif (! is_dir($path)) {
        $errors[] = sprintf('Path does not exist: %s', $path);
    } elseif (! is_dir($path.'/public')) {
        $errors[] = sprintf('No public/ directory inside %s — this does not look like a Laravel root.', $path);
    }

    return $errors;
}

/**
 * True when something is already listening on the port.
 *
 * Used to catch a port claimed by a process outside Apache. Callers must skip
 * this check for ports our own services already serve.
 */
function wm_port_in_use(int $port, string $host = '127.0.0.1', float $timeout = 0.3): bool
{
    $socket = @fsockopen($host, $port, $errno, $errstr, $timeout);

    if ($socket === false) {
        return false;
    }

    fclose($socket);

    return true;
}

/**
 * True when the live managed config binds this port.
 *
 * A port can answer for two very different reasons: an unrelated process took
 * it, or Apache is still serving a config we have edited but not applied yet.
 * Only the first is a conflict, and this tells them apart.
 */
function wm_config_has_listen(string $conf, int $port): bool
{
    return preg_match('/^[[:space:]]*Listen[[:space:]]+'.$port.'[[:space:]]*$/m', $conf) === 1;
}

/**
 * Detect the primary LAN IPv4 address, falling back to localhost.
 */
function wm_detect_host_ip(): string
{
    $output = @shell_exec('ip -4 -o addr show scope global 2>/dev/null') ?? '';

    foreach (explode("\n", $output) as $line) {
        if (preg_match('/^\d+:\s+(\S+)\s+inet\s+(\d+\.\d+\.\d+\.\d+)/', $line, $match)) {
            if (str_starts_with($match[1], 'tailscale') || str_starts_with($match[1], 'docker')) {
                continue;
            }

            return $match[2];
        }
    }

    return '127.0.0.1';
}

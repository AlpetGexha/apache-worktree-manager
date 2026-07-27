<?php

declare(strict_types=1);

/**
 * Front controller for `php -S 0.0.0.0:9999 server.php`.
 *
 * Serves index.html and a small JSON API over services.json. All privileged
 * work is delegated to bin/worktree-apply via a single sudo call.
 */

require __DIR__.'/lib.php';

const APP_DIR = __DIR__;
const STATE_FILE = __DIR__.'/services.json';
const STAGED_CONF = __DIR__.'/generated/httpd-worktrees.conf';
const REPO_ROOT = '/opt/lampp/htdocs/enginepro';

/**
 * @return array{host_ip: string, services: list<array{id: string, name: string, path: string, port: int}>}
 */
function wm_load_state(): array
{
    if (is_file(STATE_FILE)) {
        $decoded = json_decode((string) file_get_contents(STATE_FILE), true);

        if (is_array($decoded) && isset($decoded['services'])) {
            return [
                'host_ip' => (string) ($decoded['host_ip'] ?? wm_detect_host_ip()),
                'services' => array_values($decoded['services']),
            ];
        }
    }

    // First run: adopt whatever is already configured in Apache.
    $existing = is_readable(APACHE_TARGET_CONF)
        ? wm_import_config((string) file_get_contents(APACHE_TARGET_CONF))
        : [];

    $state = ['host_ip' => wm_detect_host_ip(), 'services' => $existing];
    wm_save_state($state);

    return $state;
}

function wm_save_state(array $state): void
{
    file_put_contents(
        STATE_FILE,
        json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL
    );
}

function wm_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * @return array<string, string> Worktree path => branch, from the live repo.
 */
function wm_git_worktrees(): array
{
    $output = (string) @shell_exec(
        'git -C '.escapeshellarg(REPO_ROOT).' worktree list --porcelain 2>/dev/null'
    );

    $map = [];
    foreach (wm_parse_worktrees($output) as $worktree) {
        $path = rtrim($worktree['path'], '/');

        // The main checkout is served on port 80 by the primary vhost, not here.
        if ($path === REPO_ROOT) {
            continue;
        }

        $map[$path] = $worktree['branch'];
    }

    return $map;
}

/**
 * Everything the UI needs in one payload.
 */
function wm_build_view(array $state): array
{
    $gitWorktrees = wm_git_worktrees();
    $configured = [];
    $view = [];

    foreach ($state['services'] as $service) {
        $path = rtrim($service['path'], '/');
        $configured[$path] = true;

        $service['enabled'] = $service['enabled'] ?? true;
        $service['branch'] = $gitWorktrees[$path] ?? null;
        $service['url'] = sprintf('http://%s:%d', $state['host_ip'], $service['port']);
        $service['live'] = wm_port_in_use($service['port']);
        $service['orphaned'] = ! is_dir($path);
        $service['is_worktree'] = isset($gitWorktrees[$path]);

        $view[] = $service;
    }

    $available = [];
    foreach ($gitWorktrees as $path => $branch) {
        if (! isset($configured[$path])) {
            $available[] = ['path' => $path, 'branch' => $branch, 'name' => basename($path)];
        }
    }

    return [
        'host_ip' => $state['host_ip'],
        'services' => $view,
        'available' => $available,
        'next_port' => wm_next_free_port($state['services']),
        'pending' => wm_has_pending_changes($state),
        'helper_installed' => is_executable(APPLY_HELPER),
        'app_dir' => APP_DIR,
        'rail' => wm_build_rail($view),
    ];
}

/**
 * State of each port in the visible slice of the range, for the port rail.
 *
 * Shows every allocated port plus a few free ones after the highest, so there is
 * always somewhere to click to add a service.
 *
 * @return list<array{port: int, state: string, name: string|null}>
 */
function wm_build_rail(array $services): array
{
    $byPort = [];
    foreach ($services as $service) {
        $byPort[$service['port']] = $service;
    }

    $highest = $byPort === [] ? PORT_RANGE_START - 1 : max(array_keys($byPort));
    $last = min(PORT_RANGE_END, max($highest + 4, PORT_RANGE_START + 7));

    $rail = [];
    for ($port = PORT_RANGE_START; $port <= $last; $port++) {
        $service = $byPort[$port] ?? null;

        $rail[] = [
            'port' => $port,
            'name' => $service['name'] ?? null,
            'state' => match (true) {
                $service === null => 'free',
                $service['enabled'] === false => 'stopped',
                default => 'running',
            },
        ];
    }

    return $rail;
}

/**
 * True when the generated config differs from what Apache is currently serving.
 */
function wm_has_pending_changes(array $state): bool
{
    $generated = wm_generate_config($state['services']);
    $live = is_readable(APACHE_TARGET_CONF) ? (string) file_get_contents(APACHE_TARGET_CONF) : '';

    return trim($generated) !== trim($live);
}

/**
 * Sync APP_URL in a worktree's .env to match its configured port.
 *
 * Missing .env is not an error — not every worktree has one yet.
 */
function wm_sync_env(string $path, string $url): ?string
{
    $envFile = rtrim($path, '/').'/.env';

    if (! is_file($envFile)) {
        return null;
    }

    if (! is_writable($envFile)) {
        return sprintf('.env is not writable: %s', $envFile);
    }

    $updated = wm_rewrite_app_url((string) file_get_contents($envFile), $url);
    file_put_contents($envFile, $updated);

    return null;
}

/**
 * True when a listening port is bound by Apache under a config we manage.
 *
 * Both Apache files are checked: before install.sh runs, worktree Listen lines
 * still live in httpd.conf; afterwards they live in the managed file. Without
 * this, stopping a service and starting it again before applying looks like an
 * external conflict, because Apache is still serving the previous config.
 */
function wm_port_is_ours(int $port): bool
{
    foreach ([APACHE_TARGET_CONF, APACHE_HTTPD_CONF] as $file) {
        if (! is_readable($file)) {
            continue;
        }

        if (wm_config_has_listen((string) file_get_contents($file), $port)) {
            return true;
        }
    }

    return false;
}

/** @return array{0: int, 1: string} exit code, combined output */
function wm_run_apply(): array
{
    $output = [];
    $exitCode = 0;
    exec('sudo -n '.escapeshellarg(APPLY_HELPER).' 2>&1', $output, $exitCode);

    return [$exitCode, implode("\n", $output)];
}

// ---------------------------------------------------------------------------
// Routing
// ---------------------------------------------------------------------------

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($path === '/' || $path === '/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(APP_DIR.'/index.html');
    exit;
}

if (! str_starts_with($path, '/api/')) {
    http_response_code(404);
    exit;
}

$state = wm_load_state();
$input = json_decode((string) file_get_contents('php://input'), true) ?: [];

switch (true) {
    case $path === '/api/state' && $method === 'GET':
        wm_json(wm_build_view($state));

        // no break

    case $path === '/api/host-ip' && $method === 'POST':
        $ip = trim((string) ($input['host_ip'] ?? ''));

        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            wm_json(['errors' => ['Not a valid IP address.']], 422);
        }

        $state['host_ip'] = $ip;
        wm_save_state($state);
        wm_json(wm_build_view($state));

        // no break

    case $path === '/api/services' && $method === 'POST':
        $service = [
            'name' => trim((string) ($input['name'] ?? '')),
            'path' => rtrim(trim((string) ($input['path'] ?? '')), '/'),
            'port' => (int) ($input['port'] ?? 0),
        ];

        $errors = wm_validate($service, $state['services']);

        if ($errors === [] && wm_port_in_use($service['port']) && ! wm_port_is_ours($service['port'])) {
            $errors[] = sprintf('Port %d is already in use by another process.', $service['port']);
        }

        if ($errors !== []) {
            wm_json(['errors' => $errors], 422);
        }

        $service['id'] = wm_slug($service['name']);
        $service['enabled'] = true;
        $state['services'][] = $service;
        wm_save_state($state);

        $warning = wm_sync_env($service['path'], sprintf('http://%s:%d', $state['host_ip'], $service['port']));
        wm_json(['view' => wm_build_view($state), 'warning' => $warning]);

        // no break

    case preg_match('#^/api/services/([a-z0-9-]+)$#', $path, $match) === 1 && $method === 'PUT':
        $id = $match[1];
        $index = null;

        foreach ($state['services'] as $i => $existing) {
            if ($existing['id'] === $id) {
                $index = $i;
            }
        }

        if ($index === null) {
            wm_json(['errors' => ['Service not found.']], 404);
        }

        $original = $state['services'][$index];
        $service = [
            'id' => $id,
            'name' => $original['name'],
            'path' => rtrim(trim((string) ($input['path'] ?? $original['path'])), '/'),
            'port' => (int) ($input['port'] ?? $original['port']),
            'enabled' => $original['enabled'] ?? true,
        ];

        $others = array_values(array_filter(
            $state['services'],
            static fn (array $s): bool => $s['id'] !== $id
        ));

        $errors = wm_validate($service, $others);

        // A port we already serve will answer; only flag ports we do not own.
        if ($errors === []
            && $service['port'] !== $original['port']
            && wm_port_in_use($service['port'])
            && ! wm_port_is_ours($service['port'])) {
            $errors[] = sprintf('Port %d is already in use by another process.', $service['port']);
        }

        if ($errors !== []) {
            wm_json(['errors' => $errors], 422);
        }

        $state['services'][$index] = $service;
        wm_save_state($state);

        $warning = wm_sync_env($service['path'], sprintf('http://%s:%d', $state['host_ip'], $service['port']));
        wm_json(['view' => wm_build_view($state), 'warning' => $warning]);

        // no break

    case preg_match('#^/api/services/([a-z0-9-]+)/toggle$#', $path, $match) === 1 && $method === 'POST':
        $found = false;

        foreach ($state['services'] as $i => $existing) {
            if ($existing['id'] !== $match[1]) {
                continue;
            }

            $found = true;
            $starting = ($existing['enabled'] ?? true) === false;

            // Starting re-binds the port; refuse only if something outside our
            // own config took it while the service was stopped.
            if ($starting && wm_port_in_use($existing['port']) && ! wm_port_is_ours($existing['port'])) {
                wm_json(['errors' => [
                    sprintf('Port %d is in use by another process. Free it or change the port first.', $existing['port']),
                ]], 422);
            }

            $state['services'][$i]['enabled'] = $starting;
        }

        if (! $found) {
            wm_json(['errors' => ['Service not found.']], 404);
        }

        wm_save_state($state);
        wm_json(['view' => wm_build_view($state)]);

        // no break

    case preg_match('#^/api/services/([a-z0-9-]+)$#', $path, $match) === 1 && $method === 'DELETE':
        $state['services'] = array_values(array_filter(
            $state['services'],
            static fn (array $s): bool => $s['id'] !== $match[1]
        ));
        wm_save_state($state);
        wm_json(['view' => wm_build_view($state)]);

        // no break

    case $path === '/api/apply' && $method === 'POST':
        if (! is_executable(APPLY_HELPER)) {
            wm_json([
                'ok' => false,
                'output' => "Helper not installed.\n\nRun once:\n  sudo ".APP_DIR."/install.sh",
            ], 500);
        }

        file_put_contents(STAGED_CONF, wm_generate_config($state['services']));
        [$exitCode, $output] = wm_run_apply();

        wm_json([
            'ok' => $exitCode === 0,
            'output' => $output !== '' ? $output : 'No output from helper.',
            'view' => wm_build_view($state),
        ], $exitCode === 0 ? 200 : 500);

        // no break

    case $path === '/api/preview' && $method === 'GET':
        wm_json(['config' => wm_generate_config($state['services'])]);

        // no break

    default:
        wm_json(['errors' => ['Unknown endpoint.']], 404);
}

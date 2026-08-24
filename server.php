<?php

declare(strict_types=1);

/**
 * Front controller for `php -S <bind>:<port> server.php`.
 *
 * Serves index.html and a JSON API over services.json. All privileged work is
 * delegated to the installed helper via a single sudo call; this process never
 * needs root.
 */

require __DIR__.'/lib.php';

$config = wm_config(__DIR__);

const STATE_FILE = __DIR__.'/services.json';

/**
 * @return array{host_ip: string, services: list<array<string, mixed>>}
 */
function wm_load_state(array $config): array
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
    $existing = ($config['managed_conf'] !== null && is_readable($config['managed_conf']))
        ? wm_import_config((string) file_get_contents($config['managed_conf']), $config)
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
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Worktrees of the configured repository, excluding the main checkout.
 *
 * This is also the allowlist of servable paths: a directory that git does not
 * report as a worktree can never become a DocumentRoot or receive an .env write.
 *
 * @return array<string, string> Path => branch.
 */
function wm_git_worktrees(array $config): array
{
    if ($config['repo_root'] === null) {
        return [];
    }

    $output = (string) @shell_exec(
        'git -C '.escapeshellarg((string) $config['repo_root']).' worktree list --porcelain 2>/dev/null'
    );

    $map = [];
    foreach (wm_parse_worktrees($output) as $worktree) {
        $path = rtrim($worktree['path'], '/');

        // The main checkout is served by its own vhost, not by this tool.
        if (realpath($path) === realpath((string) $config['repo_root'])) {
            continue;
        }

        // A worktree whose folder is gone cannot be served, and offering it
        // would produce an Add that fails with "path does not exist".
        if ($worktree['prunable'] || ! is_dir($path)) {
            continue;
        }

        $map[$path] = $worktree['branch'];
    }

    return $map;
}

/**
 * Worktrees git still tracks whose folder has been deleted.
 *
 * @return list<array{name: string, path: string, branch: string}>
 */
function wm_stale_worktrees(array $config): array
{
    if ($config['repo_root'] === null) {
        return [];
    }

    $output = (string) @shell_exec(
        'git -C '.escapeshellarg((string) $config['repo_root']).' worktree list --porcelain 2>/dev/null'
    );

    $stale = [];
    foreach (wm_parse_worktrees($output) as $worktree) {
        $path = rtrim($worktree['path'], '/');

        if ($worktree['prunable'] || ! is_dir($path)) {
            $stale[] = [
                'name' => $worktree['name'],
                'path' => $path,
                'branch' => $worktree['branch'],
            ];
        }
    }

    return $stale;
}

/**
 * Local branches that have no worktree yet, for the create-command builder.
 *
 * Every checked-out branch is excluded, the main checkout's included — git
 * refuses to put the same branch in two worktrees.
 *
 * @return list<string>
 */
function wm_branch_choices(array $config): array
{
    ['available' => $available] = wm_branch_state($config);

    return $available;
}

/**
 * Local branches, which are checked out, and which are free for a new worktree.
 *
 * @return array{local: list<string>, checked_out: list<string>, available: list<string>}
 */
function wm_branch_state(array $config): array
{
    static $cache = null;

    if ($cache !== null) {
        return $cache;
    }

    if ($config['repo_root'] === null) {
        return $cache = ['local' => [], 'checked_out' => [], 'available' => []];
    }

    $repo = escapeshellarg((string) $config['repo_root']);

    $checkedOut = array_values(array_filter(array_column(
        wm_parse_worktrees((string) @shell_exec("git -C $repo worktree list --porcelain 2>/dev/null")),
        'branch'
    )));

    // The format argument must be quoted: unquoted parentheses are a shell syntax error.
    $format = escapeshellarg('--format=%(refname:short)');
    $output = (string) @shell_exec("git -C $repo branch $format 2>/dev/null");

    $local = array_values(array_filter(array_map('trim', explode("\n", $output))));

    return $cache = [
        'local' => $local,
        'checked_out' => $checkedOut,
        'available' => wm_available_branches($output, $checkedOut),
    ];
}

/**
 * Everything the UI needs in one payload.
 */
function wm_build_view(array $state, array $config): array
{
    $gitWorktrees = wm_git_worktrees($config);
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
        'branches' => wm_branch_choices($config),
        'worktree_dir' => $config['worktree_dir'],
        'repo_root' => $config['repo_root'],
        'next_port' => wm_next_free_port($state['services'], (int) $config['port_start'], (int) $config['port_end']),
        'pending' => wm_has_pending_changes($state, $config),
        'helper_installed' => is_executable((string) $config['helper_path']),
        'install_command' => 'sudo '.$config['app_dir'].'/install.sh',
        'problems' => wm_config_problems($config),
        'stale' => wm_stale_worktrees($config),
        'rail' => wm_build_rail($view, $config),
    ];
}

/**
 * State of each port in the visible slice of the range, for the port rail.
 *
 * @return list<array{port: int, state: string, name: string|null}>
 */
function wm_build_rail(array $services, array $config): array
{
    $byPort = [];
    foreach ($services as $service) {
        $byPort[$service['port']] = $service;
    }

    $start = (int) $config['port_start'];
    $highest = $byPort === [] ? $start - 1 : max(array_keys($byPort));
    $last = min((int) $config['port_end'], max($highest + 4, $start + 7));

    $rail = [];
    for ($port = $start; $port <= $last; $port++) {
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
function wm_has_pending_changes(array $state, array $config): bool
{
    $generated = wm_generate_config($state['services'], $config);
    $live = ($config['managed_conf'] !== null && is_readable($config['managed_conf']))
        ? (string) file_get_contents($config['managed_conf'])
        : '';

    return trim($generated) !== trim($live);
}

/**
 * Sync APP_URL in a worktree's .env to match its configured port.
 *
 * The caller must have validated the path against the worktree allowlist first.
 * Missing .env is not an error — not every worktree has one.
 */
function wm_sync_env(string $path, string $url): ?string
{
    $envFile = rtrim($path, '/').'/.env';

    if (! is_file($envFile)) {
        return null;
    }

    if (! is_writable($envFile)) {
        return sprintf('.env is not writable, so APP_URL still points at the old port: %s', $envFile);
    }

    file_put_contents($envFile, wm_rewrite_app_url((string) file_get_contents($envFile), $url));

    return null;
}

/**
 * True when a listening port is bound by Apache under a config we manage.
 *
 * Both files are checked: before install.sh runs, worktree Listen lines may
 * still live in the main config; afterwards they live in the managed file.
 */
function wm_port_is_ours(int $port, array $config): bool
{
    foreach ([$config['managed_conf'], $config['main_conf']] as $file) {
        if ($file === null || ! is_readable($file)) {
            continue;
        }

        if (wm_config_has_listen((string) file_get_contents($file), $port)) {
            return true;
        }
    }

    return false;
}

/**
 * The account this process runs as, for diagnosing sudo failures.
 */
function wm_process_user(): string
{
    if (function_exists('posix_geteuid')) {
        $info = posix_getpwuid(posix_geteuid());

        if (is_array($info) && isset($info['name'])) {
            return (string) $info['name'];
        }
    }

    return trim((string) @shell_exec('id -un 2>/dev/null')) ?: 'unknown';
}

/** @return array{0: int, 1: string} exit code, combined output */
function wm_run_apply(array $config): array
{
    $output = [];
    $exitCode = 0;
    exec('sudo -n '.escapeshellarg((string) $config['helper_path']).' 2>&1', $output, $exitCode);
    $text = implode("\n", $output);

    // "a password is required" almost always means the sudoers rule names a
    // different account than the one serving this app — install.sh grants it to
    // whoever ran it, which is not necessarily who starts the app.
    if ($exitCode !== 0 && str_contains($text, 'password is required')) {
        $user = wm_process_user();

        $text .= "\n\n"
            ."This app is running as '$user', and the sudoers rule does not cover that account.\n"
            ."install.sh grants it to whoever ran it, which may have been someone else.\n\n"
            ."Fix it either way:\n"
            ."  - start the app as the user you installed with, or\n"
            ."  - grant this one too:  sudo ".$config['app_dir']."/install.sh --user $user\n\n"
            .'Do not put a sudo password in a config file; the rule exists so none is needed.';
    }

    return [$exitCode, $text];
}

// ---------------------------------------------------------------------------
// Routing
// ---------------------------------------------------------------------------

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Optional shared-secret auth. Off unless auth_token is configured; see README.
if ($config['auth_token'] !== null && $config['auth_token'] !== '') {
    $supplied = $_SERVER['HTTP_X_WM_TOKEN'] ?? ($_GET['token'] ?? '');

    if (! hash_equals((string) $config['auth_token'], (string) $supplied)) {
        if (str_starts_with($path, '/api/')) {
            wm_json(['errors' => ['Wrong or missing token.']], 401);
        }

        http_response_code(401);
        header('Content-Type: text/plain');
        exit("Unauthorized.\n\nOpen this page with ?token=YOUR_TOKEN appended to the URL.\n");
    }
}

$staticFiles = [
    '/img/lightmode.png' => __DIR__.'/img/lightmode.png',
    '/img/darkmode.png' => __DIR__.'/img/darkmode.png',
];

if (isset($staticFiles[$path])) {
    $file = $staticFiles[$path];

    if (! is_file($file)) {
        http_response_code(404);
        exit;
    }

    header('Content-Type: image/png');
    readfile($file);
    exit;
}

if ($path === '/' || $path === '/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__.'/index.html');
    exit;
}

if (! str_starts_with($path, '/api/')) {
    http_response_code(404);
    exit;
}

$state = wm_load_state($config);
$input = json_decode((string) file_get_contents('php://input'), true) ?: [];
$allowedPaths = array_keys(wm_git_worktrees($config));

switch (true) {
    case $path === '/api/state' && $method === 'GET':
        wm_json(wm_build_view($state, $config));

        // no break

    case $path === '/api/host-ip' && $method === 'POST':
        $ip = trim((string) ($input['host_ip'] ?? ''));

        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            wm_json(['errors' => ['Not a valid IP address.']], 422);
        }

        $state['host_ip'] = $ip;
        wm_save_state($state);
        wm_json(wm_build_view($state, $config));

        // no break

    case $path === '/api/services' && $method === 'POST':
        $service = [
            'name' => trim((string) ($input['name'] ?? '')),
            'path' => rtrim(trim((string) ($input['path'] ?? '')), '/'),
            'port' => (int) ($input['port'] ?? 0),
        ];

        $errors = wm_validate($service, $state['services'], $config, $allowedPaths);

        if ($errors === [] && wm_port_in_use($service['port']) && ! wm_port_is_ours($service['port'], $config)) {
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
        wm_json(['view' => wm_build_view($state, $config), 'warning' => $warning]);

        // no break

    case preg_match('#^/api/services/([a-z0-9-]+)$#', $path, $match) === 1 && $method === 'PUT':
        $index = null;
        foreach ($state['services'] as $i => $existing) {
            if ($existing['id'] === $match[1]) {
                $index = $i;
            }
        }

        if ($index === null) {
            wm_json(['errors' => ['Service not found.']], 404);
        }

        $original = $state['services'][$index];
        $service = [
            'id' => $match[1],
            'name' => $original['name'],
            'path' => rtrim(trim((string) ($input['path'] ?? $original['path'])), '/'),
            'port' => (int) ($input['port'] ?? $original['port']),
            'enabled' => $original['enabled'] ?? true,
        ];

        $others = array_values(array_filter(
            $state['services'],
            static fn (array $s): bool => $s['id'] !== $match[1]
        ));

        $errors = wm_validate($service, $others, $config, $allowedPaths);

        if ($errors === []
            && $service['port'] !== $original['port']
            && wm_port_in_use($service['port'])
            && ! wm_port_is_ours($service['port'], $config)) {
            $errors[] = sprintf('Port %d is already in use by another process.', $service['port']);
        }

        if ($errors !== []) {
            wm_json(['errors' => $errors], 422);
        }

        $state['services'][$index] = $service;
        wm_save_state($state);

        $warning = wm_sync_env($service['path'], sprintf('http://%s:%d', $state['host_ip'], $service['port']));
        wm_json(['view' => wm_build_view($state, $config), 'warning' => $warning]);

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
            if ($starting
                && wm_port_in_use($existing['port'])
                && ! wm_port_is_ours($existing['port'], $config)) {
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
        wm_json(['view' => wm_build_view($state, $config)]);

        // no break

    case preg_match('#^/api/services/([a-z0-9-]+)$#', $path, $match) === 1 && $method === 'DELETE':
        $state['services'] = array_values(array_filter(
            $state['services'],
            static fn (array $s): bool => $s['id'] !== $match[1]
        ));
        wm_save_state($state);
        wm_json(['view' => wm_build_view($state, $config)]);

        // no break

    case $path === '/api/apply' && $method === 'POST':
        $problems = wm_config_problems($config);
        if ($problems !== []) {
            wm_json(['ok' => false, 'output' => "Configuration problems:\n\n - ".implode("\n - ", $problems)], 500);
        }

        if (! is_executable((string) $config['helper_path'])) {
            wm_json([
                'ok' => false,
                'output' => "Helper not installed.\n\nRun once:\n  sudo ".$config['app_dir']."/install.sh",
            ], 500);
        }

        @mkdir(dirname((string) $config['staged_conf']), 0755, true);
        file_put_contents((string) $config['staged_conf'], wm_generate_config($state['services'], $config));

        [$exitCode, $output] = wm_run_apply($config);

        wm_json([
            'ok' => $exitCode === 0,
            'output' => $output !== '' ? $output : 'No output from helper.',
            'view' => wm_build_view($state, $config),
        ], $exitCode === 0 ? 200 : 500);

        // no break

    case $path === '/api/worktree-command' && $method === 'POST':
        $branch = trim((string) ($input['branch'] ?? ''));
        $dir = trim((string) ($input['dir'] ?? ''));
        $errors = [];

        if (! wm_is_safe_branch($branch)) {
            $errors[] = $branch === ''
                ? 'Enter a branch name.'
                : 'That is not a valid branch name. Avoid spaces, quotes and ~^:?*[\\.';
        }

        if ($dir === '') {
            $dir = wm_slug($branch);
        }

        if (! wm_is_safe_dirname($dir)) {
            $errors[] = 'Folder name may only contain letters, digits, dot, dash and underscore.';
        }

        if ($config['repo_root'] === null) {
            $errors[] = 'No repository configured, so there is nowhere to create a worktree.';
        }

        if ($errors !== []) {
            wm_json(['errors' => $errors], 422);
        }

        // Derived, never taken from the client: -b is right only for a branch
        // that does not exist yet, and wrong for one that does.
        $branchState = wm_branch_state($config);
        $mode = wm_resolve_branch_mode($branch, $branchState['local'], $branchState['checked_out']);

        if ($mode['checked_out']) {
            wm_json(['errors' => [
                sprintf('"%s" is already checked out in another worktree. Git allows a branch in only one.', $branch),
            ]], 422);
        }

        wm_json([
            'command' => wm_worktree_command(
                $branch,
                $dir,
                $mode['create'],
                [
                    'dirs' => (bool) ($input['dirs'] ?? false),
                    'env' => (bool) ($input['env'] ?? false),
                    'composer' => (bool) ($input['composer'] ?? false),
                    'key' => (bool) ($input['key'] ?? false),
                    'npm' => (bool) ($input['npm'] ?? false),
                ],
                $config
            ),
            'dir' => $dir,
            'branch_exists' => $mode['exists'],
        ]);

        // no break

    case $path === '/api/preview' && $method === 'GET':
        wm_json(['config' => wm_generate_config($state['services'], $config)]);

        // no break

    default:
        wm_json(['errors' => ['Unknown endpoint.']], 404);
}

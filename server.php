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

/** Seconds after which a removal marker is treated as left behind by a crashed request. */
const REMOVAL_MARKER_TTL = 900;

/**
 * @return array{host_ip: string, services: list<array<string, mixed>>, removing: array<string, int>, meta: array<string, array<string, mixed>>}
 */
function wm_load_state(array $config): array
{
    if (is_file(STATE_FILE)) {
        $decoded = json_decode((string) file_get_contents(STATE_FILE), true);

        // Never fall through to the first-run import here: that would replace
        // the saved services with whatever Apache last had.
        if (! is_array($decoded) || ! isset($decoded['services'])) {
            wm_json(['errors' => [sprintf('%s is not valid JSON. Fix or delete it, then reload.', STATE_FILE)]], 500);
        }

        return [
            'host_ip' => (string) ($decoded['host_ip'] ?? wm_detect_host_ip()),
            'services' => array_values($decoded['services']),
            'removing' => array_filter(
                (array) ($decoded['removing'] ?? []),
                static fn (mixed $since): bool => (int) $since > time() - REMOVAL_MARKER_TTL
            ),
            'meta' => (array) ($decoded['meta'] ?? []),
        ];
    }

    // First run: adopt whatever is already configured in Apache.
    $existing = ($config['managed_conf'] !== null && is_readable($config['managed_conf']))
        ? wm_import_config((string) file_get_contents($config['managed_conf']), $config)
        : [];

    $state = ['host_ip' => wm_detect_host_ip(), 'services' => $existing, 'removing' => [], 'meta' => []];
    wm_save_state($state);

    return $state;
}

/**
 * Write services.json atomically: readers that do not take the lock see the
 * old file or the new one, never a half-written one.
 */
function wm_save_state(array $state): void
{
    if (($state['removing'] ?? []) === []) {
        unset($state['removing']);
    }

    if (($state['meta'] ?? []) === []) {
        unset($state['meta']);
    }

    $temp = STATE_FILE.'.'.getmypid().'.tmp';
    $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

    // A failed or short write must never replace the good file.
    if ($json === false || @file_put_contents($temp, $json.PHP_EOL) === false) {
        @unlink($temp);
        wm_json(['errors' => [sprintf('Could not write %s, so the change was not saved. Check that %s is writable by %s.', STATE_FILE, __DIR__, wm_process_user())]], 500);
    }

    @chmod($temp, is_file(STATE_FILE) ? fileperms(STATE_FILE) & 0777 : 0644);

    if (! @rename($temp, STATE_FILE)) {
        @unlink($temp);
        wm_json(['errors' => [sprintf('Could not replace %s, so the change was not saved. Check that %s is writable by %s.', STATE_FILE, __DIR__, wm_process_user())]], 500);
    }
}

/**
 * Hold an exclusive lock on services.json, so parallel workers cannot overwrite
 * each other's changes. Call it before loading state. It is held until the
 * request ends, or until called with false.
 */
function wm_lock_state(bool $locked = true): void
{
    static $handle = null;

    if ($locked && $handle === null) {
        $handle = @fopen(STATE_FILE.'.lock', 'c');

        if ($handle === false || ! flock($handle, LOCK_EX)) {
            $handle = null;
            wm_json(['errors' => [sprintf('Could not lock %s.lock. Check that %s is writable by %s.', STATE_FILE, __DIR__, wm_process_user())]], 500);
        }
    } elseif (! $locked && $handle !== null) {
        flock($handle, LOCK_UN);
        fclose($handle);
        $handle = null;
    }
}

/**
 * DocumentRoots in the config Apache is running now: the managed file, which
 * Apply has not yet changed, plus the main config and every file it includes,
 * where vhosts added by hand live.
 *
 * @return list<string>
 */
function wm_served_paths(array $config): array
{
    static $cache = null;

    if ($cache === null) {
        $seen = [];
        $cache = [];

        foreach ([$config['main_conf'], $config['managed_conf']] as $file) {
            if ($file !== null) {
                array_push($cache, ...wm_conf_document_roots((string) $file, null, $seen));
            }
        }
    }

    return $cache;
}

/**
 * Refuse a change to a service whose worktree is being removed.
 */
function wm_refuse_if_removing(array $state, string $path): void
{
    if (wm_path_in($path, array_keys($state['removing']))) {
        wm_json(['errors' => [sprintf('"%s" is being removed.', basename($path))]], 409);
    }
}

function wm_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('X-Content-Type-Options: nosniff');
    // Logs and job output can hold bytes that are not UTF-8.
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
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
    $servedPaths = wm_served_paths($config);
    $removing = array_keys($state['removing'] ?? []);
    $configured = [];
    $view = [];

    foreach ($state['services'] as $service) {
        $path = rtrim($service['path'], '/');
        $configured[$path] = true;

        $service['enabled'] = $service['enabled'] ?? true;
        $service['branch'] = $gitWorktrees[$path] ?? null;
        $service['url'] = sprintf('http://%s:%d', $state['host_ip'], $service['port']);
        $service['orphaned'] = ! is_dir($path);
        $service['served'] = wm_path_served($path, $servedPaths);
        $service['removing'] = wm_path_in($path, $removing);
        $service['meta'] = $state['meta'][$path] ?? null;
        $service['actions'] = $service['orphaned'] ? [] : wm_available_actions($path);

        $view[] = $service;
    }

    $available = [];
    foreach ($gitWorktrees as $path => $branch) {
        if (! isset($configured[$path])) {
            $available[] = [
                'path' => $path,
                'branch' => $branch,
                'name' => basename($path),
                'removing' => wm_path_in($path, $removing),
                'served' => wm_path_served($path, $servedPaths),
                'meta' => $state['meta'][$path] ?? null,
                'actions' => wm_available_actions($path),
            ];
        }
    }

    $owners = array_values(array_unique(array_filter(array_map(
        static fn (array $meta): string => (string) ($meta['owner'] ?? ''),
        $state['meta'] ?? []
    ))));
    sort($owners);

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
        'can_manage' => wm_can_manage($config),
        'build' => wm_page_build(),
        'action_labels' => array_map(static fn (array $action): string => $action['label'], wm_maintenance_actions()),
        'owners' => $owners,
        'create' => [
            'available' => is_executable(wm_create_script()),
            'base' => wm_read_env_value(__DIR__.'/skills/worktree/local.env', 'WT_BASE') ?? 'origin/HEAD',
        ],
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

/**
 * True when this request may remove worktrees, run jobs and read logs.
 *
 * All three reach beyond the config: they delete files, run commands as this
 * account, or show logs that can hold secrets. Without an auth_token they are
 * allowed only from this machine.
 */
function wm_can_manage(array $config): bool
{
    static $allowed = null;

    return $allowed ??= wm_removal_allowed($config['auth_token'], (string) ($_SERVER['REMOTE_ADDR'] ?? ''), wm_own_addresses());
}

/**
 * Changes whenever the page or the API changes, so a page left open across an
 * update can tell that its code no longer matches the API, and reload.
 */
function wm_page_build(): string
{
    $stamps = array_map(
        static fn (string $file): string => (string) @filemtime(__DIR__.'/'.$file).'-'.(string) @filesize(__DIR__.'/'.$file),
        ['index.html', 'server.php', 'lib.php']
    );

    return substr(md5(implode('|', $stamps)), 0, 12);
}

function wm_require_manage(array $config): void
{
    if (! wm_can_manage($config)) {
        wm_json(['errors' => [
            'Removing worktrees, running jobs and reading logs work only on this machine unless auth_token is set in config.php.',
        ]], 403);
    }
}

/**
 * The /worktree skill script, which the create job runs.
 */
function wm_create_script(): string
{
    return __DIR__.'/skills/worktree/scripts/new-worktree.sh';
}

/**
 * Start a command detached from this request, in its own session, so it keeps
 * running after the response is sent.
 *
 * A child inherits this server's sockets. Holding the request's socket would
 * keep the response open until the job ends, and holding the listening socket
 * would keep the manager's port bound across a restart, so every descriptor
 * above stderr is closed first.
 *
 * @param  list<string>  $argv
 */
function wm_spawn(array $argv): void
{
    $closeAndRun = 'for fd in /proc/$$/fd/*; do n=${fd##*/}; [ "$n" -gt 2 ] && eval "exec $n>&-"; done; exec setsid "$@"';

    exec('bash -c '.escapeshellarg($closeAndRun).' spawn '.implode(' ', array_map('escapeshellarg', $argv)).' < /dev/null > /dev/null 2>&1 &');
}

/**
 * Every job record, newest first.
 *
 * @return list<array<string, mixed>>
 */
function wm_jobs(array $config): array
{
    $dir = wm_job_dir($config);
    $jobs = [];

    foreach (glob($dir.'/*.json') ?: [] as $file) {
        $job = wm_job_read($dir, basename($file, '.json'));

        if ($job !== null) {
            $jobs[] = $job;
        }
    }

    usort($jobs, static fn (array $a, array $b): int => $b['created_at'] <=> $a['created_at']);

    return $jobs;
}

/**
 * A job as the page sees it: no arguments or environment, plus whether it runs.
 *
 * @param  array<string, mixed>  $job
 * @return array<string, mixed>
 */
function wm_job_summary(array $job): array
{
    return [
        'id' => $job['id'],
        'kind' => $job['kind'],
        'label' => $job['label'],
        'path' => $job['path'],
        'created_at' => $job['created_at'],
        'finished_at' => $job['finished_at'] ?? null,
        'exit_code' => $job['exit_code'] ?? null,
        'running' => wm_job_running($job, time()),
    ];
}

/**
 * The running job for a worktree, or null.
 *
 * @return array<string, mixed>|null
 */
function wm_running_job_for(array $config, string $path): ?array
{
    foreach (wm_jobs($config) as $job) {
        if (wm_path_in((string) $job['path'], [$path]) && wm_job_running($job, time())) {
            return $job;
        }
    }

    return null;
}

/**
 * Record a job, start its runner, and keep only the newest 50 records.
 *
 * @param  list<string>  $argv
 * @return array<string, mixed>
 */
function wm_start_job(array $config, string $kind, string $label, string $path, array $argv, string $cwd): array
{
    $dir = wm_job_dir($config);
    @mkdir($dir, 0775, true);

    $job = [
        'id' => bin2hex(random_bytes(8)),
        'kind' => $kind,
        'label' => $label,
        'path' => $path,
        'argv' => $argv,
        'cwd' => $cwd,
        'env' => [
            'PATH' => wm_job_path($config, (string) getenv('PATH'), (string) getenv('HOME')),
            'GIT_TERMINAL_PROMPT' => '0',
            'COMPOSER_NO_INTERACTION' => '1',
            // The create script calls back into this manager; this is the port it really listens on.
            'WM_PORT' => (string) ($_SERVER['SERVER_PORT'] ?? $config['port']),
        ],
        'created_at' => time(),
        'finished_at' => null,
        'exit_code' => null,
        'pid' => null,
    ];

    wm_job_write($dir, $job);
    touch($dir.'/'.$job['id'].'.log');
    wm_spawn([PHP_BINARY, __DIR__.'/bin/job.php', $job['id']]);

    foreach (array_slice(wm_jobs($config), 50) as $old) {
        if (! wm_job_running($old, time())) {
            @unlink($dir.'/'.$old['id'].'.json');
            @unlink($dir.'/'.$old['id'].'.log');
        }
    }

    return $job;
}

/**
 * Cleanup insights from the cache, starting a background refresh when the
 * cache is missing, older than ten minutes, or a refresh was asked for.
 *
 * @return array{generated_at: int|null, base: string|null, refreshing: bool, worktrees: array<string, array<string, mixed>>}
 */
function wm_insights(array $state, array $config, bool $refresh): array
{
    $var = wm_var_dir($config);
    @mkdir($var, 0775, true);

    $cache = is_file($var.'/insights.json')
        ? (json_decode((string) file_get_contents($var.'/insights.json'), true) ?: [])
        : [];

    $lock = @fopen($var.'/insights.lock', 'c');
    $refreshing = $lock !== false && ! flock($lock, LOCK_EX | LOCK_NB);
    if ($lock !== false) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    if (! $refreshing && ($refresh || ($cache['generated_at'] ?? 0) < time() - 600)) {
        wm_spawn([PHP_BINARY, __DIR__.'/bin/insights.php']);
        $refreshing = true;
    }

    $locks = array_filter($state['meta'] ?? [], static fn (array $meta): bool => ($meta['locked'] ?? false) === true);
    $worktrees = [];

    foreach ((array) ($cache['worktrees'] ?? []) as $path => $insight) {
        $insight['candidate'] = wm_cleanup_candidate($insight, isset($locks[$path]), time(), (int) $config['cleanup_idle_days']);
        $worktrees[$path] = $insight;
    }

    return [
        'generated_at' => $cache['generated_at'] ?? null,
        'base' => $cache['base'] ?? null,
        'refreshing' => $refreshing,
        'idle_days' => (int) $config['cleanup_idle_days'],
        'worktrees' => $worktrees,
    ];
}

/**
 * Health of every service: an HTTP request to each running, applied port, all
 * at once so one slow app does not hold up the rest.
 *
 * Each request boots an app, so results are shared: kept for 50 seconds while
 * the services and the live config stay the same, and a request that arrives
 * during a check waits for it rather than starting another.
 *
 * @return array<string, array{state: string, code: int|null, ms: int|null, detail: string|null}>
 */
function wm_health(array $state, array $config): array
{
    $liveText = ($config['managed_conf'] !== null && is_readable($config['managed_conf']))
        ? (string) file_get_contents($config['managed_conf'])
        : '';
    $signature = md5(json_encode($state['services']).$liveText.$config['health_path']);

    $var = wm_var_dir($config);
    @mkdir($var, 0775, true);
    $lock = @fopen($var.'/health.lock', 'c');
    if ($lock !== false) {
        flock($lock, LOCK_EX);
    }

    $cached = json_decode((string) @file_get_contents($var.'/health.json'), true);
    if (is_array($cached) && ($cached['signature'] ?? '') === $signature && ($cached['at'] ?? 0) > time() - 50) {
        return $cached['health'];
    }

    $health = wm_probe_services($state, $config, wm_import_config($liveText, $config));

    $temp = $var.'/health.json.'.getmypid().'.tmp';
    if (@file_put_contents($temp, (string) json_encode(['signature' => $signature, 'at' => time(), 'health' => $health])) !== false) {
        @rename($temp, $var.'/health.json');
    }

    return $health;
}

/**
 * Request health_path from every running service whose vhost is live.
 *
 * @param  list<array{port: int, path: string}>  $live  Vhosts in the config Apache runs
 * @return array<string, array{state: string, code: int|null, ms: int|null, detail: string|null}>
 */
function wm_probe_services(array $state, array $config, array $live): array
{
    $timeout = 10;

    $multi = curl_multi_init();
    $handles = [];
    $health = [];

    foreach ($state['services'] as $service) {
        $applied = false;
        foreach ($live as $vhost) {
            if ($vhost['port'] === (int) $service['port'] && wm_path_in($vhost['path'], [$service['path']])) {
                $applied = true;
            }
        }

        $enabled = ($service['enabled'] ?? true) !== false;
        $health[$service['id']] = ['state' => wm_health_state($enabled, $applied, null), 'code' => null, 'ms' => null, 'detail' => null];

        if (! $enabled || ! $applied) {
            continue;
        }

        $handle = curl_init(sprintf('http://127.0.0.1:%d/%s', $service['port'], ltrim((string) $config['health_path'], '/')));
        curl_setopt_array($handle, [
            CURLOPT_NOBODY => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        curl_multi_add_handle($multi, $handle);
        $handles[$service['id']] = $handle;
    }

    // curl_errno() does not report on handles run by a multi handle; each
    // transfer's own result comes from curl_multi_info_read().
    $results = [];
    do {
        $status = curl_multi_exec($multi, $active);
        while (($done = curl_multi_info_read($multi)) !== false) {
            $results[spl_object_id($done['handle'])] = (int) $done['result'];
        }
        if ($active) {
            curl_multi_select($multi, 1.0);
        }
    } while ($active && $status === CURLM_OK);

    foreach ($handles as $id => $handle) {
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $probe = wm_probe_result($results[spl_object_id($handle)] ?? CURLE_OK, $code, $timeout);

        $health[$id] = [
            'state' => $probe['state'],
            'code' => $code === 0 ? null : $code,
            'ms' => (int) round(curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1000),
            'detail' => $probe['detail'],
        ];

        curl_multi_remove_handle($multi, $handle);
    }

    curl_multi_close($multi);

    return $health;
}

// ---------------------------------------------------------------------------
// Routing
// ---------------------------------------------------------------------------

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Refuse requests addressed to another site's name, which is what DNS
// rebinding looks like from here. Checked before anything else is served.
if (! wm_host_allowed((string) ($_SERVER['HTTP_HOST'] ?? ''), (array) $config['allowed_hosts'], (string) gethostname())) {
    http_response_code(421);
    header('Content-Type: text/plain');
    exit("This manager does not answer to that host name.\n\nOpen it by IP address, or add the name to allowed_hosts in config.php.\n");
}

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
    header('Cache-Control: no-cache');
    readfile(__DIR__.'/index.html');
    exit;
}

if (! str_starts_with($path, '/api/')) {
    http_response_code(404);
    exit;
}

if ($method !== 'GET') {
    $crossSite = wm_cross_site_blocker(
        $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? null,
        $_SERVER['HTTP_ORIGIN'] ?? null,
        (string) ($_SERVER['HTTP_HOST'] ?? '')
    );

    if ($crossSite !== null) {
        wm_json(['errors' => [$crossSite]], 403);
    }

    // Removal releases the lock while git runs, so several can run at once.
    wm_lock_state();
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

        wm_refuse_if_removing($state, $service['path']);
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
        wm_refuse_if_removing($state, $original['path']);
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

        wm_refuse_if_removing($state, $service['path']);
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

    case $path === '/api/services/swap' && $method === 'POST':
        $indexes = [];
        foreach ([(string) ($input['a'] ?? ''), (string) ($input['b'] ?? '')] as $id) {
            foreach ($state['services'] as $i => $existing) {
                if ($existing['id'] === $id) {
                    $indexes[] = $i;
                }
            }
        }

        if (count($indexes) !== 2 || $indexes[0] === $indexes[1]) {
            wm_json(['errors' => ['Pick two different services to swap.']], 422);
        }

        [$first, $second] = $indexes;
        wm_refuse_if_removing($state, $state['services'][$first]['path']);
        wm_refuse_if_removing($state, $state['services'][$second]['path']);

        // A stopped service's port may have been taken since; a running
        // service moving onto it would stop Apache from starting on Apply.
        foreach ([[$first, $second], [$second, $first]] as [$mover, $from]) {
            $newPort = (int) $state['services'][$from]['port'];

            if (($state['services'][$mover]['enabled'] ?? true) !== false
                && wm_port_in_use($newPort)
                && ! wm_port_is_ours($newPort, $config)) {
                wm_json(['errors' => [
                    sprintf('Port %d is in use by another process, so %s cannot move to it.', $newPort, $state['services'][$mover]['name']),
                ]], 422);
            }
        }

        $firstPort = $state['services'][$first]['port'];
        $state['services'][$first]['port'] = $state['services'][$second]['port'];
        $state['services'][$second]['port'] = $firstPort;
        wm_save_state($state);

        $warnings = array_filter(array_map(
            static fn (array $s): ?string => wm_path_in($s['path'], $allowedPaths)
                ? wm_sync_env($s['path'], sprintf('http://%s:%d', $state['host_ip'], $s['port']))
                : null,
            [$state['services'][$first], $state['services'][$second]]
        ));
        wm_json(['view' => wm_build_view($state, $config), 'warning' => $warnings === [] ? null : implode(' ', $warnings)]);

        // no break

    case preg_match('#^/api/services/([a-z0-9-]+)/toggle$#', $path, $match) === 1 && $method === 'POST':
        $found = false;

        foreach ($state['services'] as $i => $existing) {
            if ($existing['id'] !== $match[1]) {
                continue;
            }

            $found = true;
            wm_refuse_if_removing($state, $existing['path']);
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

    case $path === '/api/worktrees/remove' && $method === 'POST':
        wm_require_manage($config);

        $target = rtrim(trim((string) ($input['path'] ?? '')), '/');
        $blocker = wm_removal_blocker(
            $target,
            $state['services'],
            $allowedPaths,
            $config['repo_root'],
            wm_served_paths($config),
            array_keys($state['removing']),
            array_map(
                static fn (array $meta): string => (string) ($meta['owner'] ?? ''),
                array_filter($state['meta'], static fn (array $meta): bool => ($meta['locked'] ?? false) === true)
            )
        );

        if ($blocker === null && wm_running_job_for($config, $target) !== null) {
            $blocker = sprintf('A job is still running in "%s". Wait for it to finish.', basename($target));
        }

        if ($blocker !== null) {
            wm_json(['errors' => [$blocker]], 422);
        }

        $real = (string) realpath($target);
        $force = ($input['force'] ?? false) === true;

        // Mark the worktree as being removed, so no request starts, swaps or
        // re-adds its service while it is checked and deleted, then let other
        // requests run: the checks below walk the whole tree.
        $state['removing'][$real] = time();
        wm_save_state($state);
        wm_lock_state(false);

        $refuse = static function (array $payload) use ($config, $real): never {
            wm_lock_state();
            $state = wm_load_state($config);
            unset($state['removing'][$real]);
            wm_save_state($state);
            wm_json($payload, 422);
        };

        $unremovable = wm_unremovable_dir($real);
        $reclaimOutput = '';

        // Folders the web server created belong to its account; the root helper
        // hands them over. Only once git will go ahead: a remove it refuses must
        // leave the worktree's ownership as it was.
        if ($unremovable !== null && wm_helper_can_reclaim((string) $config['helper_path'])) {
            $refusal = wm_git_remove_refusal((string) $config['repo_root'], $real, $force);

            if ($refusal !== null) {
                $refuse(['errors' => [$refusal], 'needs_force' => wm_remove_needs_force($refusal)]);
            }

            $output = [];
            $exitCode = 0;
            exec('sudo -n '.escapeshellarg((string) $config['helper_path']).' reclaim '.escapeshellarg($real).' 2>&1', $output, $exitCode);
            $reclaimOutput = $exitCode === 0
                ? sprintf('Its folders owned by the web server were taken over, but this one belongs to another account. Take ownership:  sudo chown -R %s %s', wm_process_user(), $real)
                : 'Taking ownership failed: '.trim(implode("\n", $output));
            $unremovable = wm_unremovable_dir($real);
        }

        if ($unremovable !== null) {
            $user = wm_process_user();
            $refuse(['errors' => [sprintf(
                "%s cannot be deleted by '%s' (Apache probably created it), so git would remove only part of the worktree. Nothing was deleted. %s",
                $unremovable,
                $user,
                $reclaimOutput !== ''
                    ? $reclaimOutput
                    : sprintf('To let Remove fix this itself, run once:  sudo %s/install.sh  — or take ownership now:  sudo chown -R %s %s', $config['app_dir'], $user, $real)
            )]]);
        }

        $sizeKib = (int) trim((string) @shell_exec('du -sk '.escapeshellarg($real).' 2>/dev/null | cut -f1'));

        $output = [];
        $exitCode = 0;
        // LC_ALL=C keeps git's refusal in English, which wm_remove_needs_force matches.
        exec(
            'LC_ALL=C git -C '.escapeshellarg((string) $config['repo_root']).' worktree remove '
                .($force ? '--force ' : '')
                .escapeshellarg($real).' 2>&1',
            $output,
            $exitCode
        );
        $text = implode("\n", $output);

        wm_lock_state();
        $state = wm_load_state($config);
        unset($state['removing'][$real]);

        if ($exitCode !== 0) {
            wm_save_state($state);
            wm_json([
                'errors' => [$text !== '' ? $text : 'git worktree remove failed.'],
                'needs_force' => wm_remove_needs_force($text),
            ], 422);
        }

        // The stopped service that pointed here has nothing left to serve.
        $state['services'] = array_values(array_filter(
            $state['services'],
            static fn (array $s): bool => ! in_array(rtrim($s['path'], '/'), [$real, $target], true)
        ));
        unset($state['meta'][$real], $state['meta'][$target]);
        wm_save_state($state);

        wm_json([
            'view' => wm_build_view($state, $config),
            'freed' => $sizeKib > 0 ? wm_format_kib($sizeKib) : null,
        ]);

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

        $stageError = wm_stage_config((string) $config['staged_conf'], wm_generate_config($state['services'], $config));

        if ($stageError !== null) {
            wm_json(['ok' => false, 'output' => $stageError], 500);
        }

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

    case $path === '/api/insights' && $method === 'GET':
        wm_json(wm_insights($state, $config, ($_GET['refresh'] ?? '') === '1'));

        // no break

    case $path === '/api/health' && $method === 'GET':
        wm_json(['health' => wm_health($state, $config)]);

        // no break

    case $path === '/api/meta' && $method === 'POST':
        $target = rtrim(trim((string) ($input['path'] ?? '')), '/');

        if (! wm_path_in($target, [...$allowedPaths, ...array_column($state['services'], 'path')])) {
            wm_json(['errors' => ['That path is not a worktree of this repository.']], 422);
        }

        [$meta, $errors] = wm_validate_meta($input);

        if ($errors !== []) {
            wm_json(['errors' => $errors], 422);
        }

        if (wm_meta_is_empty($meta)) {
            unset($state['meta'][$target]);
        } else {
            $state['meta'][$target] = $meta;
        }

        wm_save_state($state);
        wm_json(['view' => wm_build_view($state, $config)]);

        // no break

    case $path === '/api/logs' && $method === 'GET':
        wm_require_manage($config);

        $target = rtrim(trim((string) ($_GET['path'] ?? '')), '/');
        $source = (string) ($_GET['source'] ?? '');
        $lines = max(20, min(1000, (int) ($_GET['lines'] ?? 200)));

        if (! wm_path_in($target, $allowedPaths)) {
            wm_json(['errors' => ['That path is not a worktree of this repository.']], 422);
        }

        if ($source === 'laravel') {
            $file = wm_newest_laravel_log($target);
        } elseif ($source === 'apache') {
            $service = array_values(array_filter($state['services'], static fn (array $s): bool => wm_path_in($s['path'], [$target])))[0] ?? null;
            $file = $service !== null ? wm_apache_error_log($service['id'], $config) : null;
        } else {
            wm_json(['errors' => ['Pick the apache or laravel log.']], 422);
        }

        $text = $file !== null ? wm_tail_file($file, $lines) : null;

        wm_json([
            'file' => $file,
            'text' => $text,
            'message' => match (true) {
                $file === null && $source === 'apache' => 'Apache keeps a log only for a worktree that has a port here.',
                $file === null => 'No storage/logs/laravel*.log in this worktree yet.',
                $text === null => sprintf('%s does not exist yet or cannot be read by this app.', $file),
                $text === '' => 'The log is empty.',
                default => null,
            },
        ]);

        // no break

    case $path === '/api/jobs' && $method === 'GET':
        wm_require_manage($config);
        wm_json(['jobs' => array_map('wm_job_summary', array_slice(wm_jobs($config), 0, 20))]);

        // no break

    case preg_match('#^/api/jobs/([a-f0-9]{16})$#', $path, $match) === 1 && $method === 'GET':
        wm_require_manage($config);

        $job = wm_job_read(wm_job_dir($config), $match[1]);

        if ($job === null) {
            wm_json(['errors' => ['No such job.']], 404);
        }

        $log = wm_job_dir($config).'/'.$job['id'].'.log';
        $offset = max(0, (int) ($_GET['offset'] ?? 0));
        $size = is_file($log) ? (int) filesize($log) : 0;
        $output = '';

        if ($offset < $size) {
            $handle = fopen($log, 'rb');
            fseek($handle, $offset);
            $output = (string) fread($handle, 262144);
            fclose($handle);
        }

        wm_json(['job' => wm_job_summary($job), 'output' => $output, 'offset' => $offset + strlen($output)]);

        // no break

    case $path === '/api/jobs' && $method === 'POST':
        wm_require_manage($config);

        if (($input['kind'] ?? '') === 'create') {
            $branch = trim((string) ($input['branch'] ?? ''));
            $dir = trim((string) ($input['dir'] ?? '')) ?: wm_slug($branch);
            $errors = [];

            if (! wm_is_safe_branch($branch)) {
                $errors[] = 'That is not a valid branch name.';
            }
            if (! wm_is_safe_dirname($dir)) {
                $errors[] = 'Folder name may only contain letters, digits, dot, dash and underscore.';
            }
            if ($config['repo_root'] === null || ! is_executable(wm_create_script())) {
                $errors[] = 'Creating needs a repository and an executable skills/worktree/scripts/new-worktree.sh.';
            }
            if (wm_next_free_port($state['services'], (int) $config['port_start'], (int) $config['port_end']) === null) {
                $errors[] = 'Every port in the range is taken, so the new worktree could not be served.';
            }
            if ($errors === []) {
                $branchState = wm_branch_state($config);
                if (wm_resolve_branch_mode($branch, $branchState['local'], $branchState['checked_out'])['checked_out']) {
                    $errors[] = sprintf('"%s" is already checked out in another worktree. Git allows a branch in only one.', $branch);
                }
            }
            if ($errors !== []) {
                wm_json(['errors' => $errors], 422);
            }

            $target = rtrim((string) $config['repo_root'], '/').'/'.trim((string) $config['worktree_dir'], '/').'/'.$dir;

            if (wm_running_job_for($config, $target) !== null) {
                wm_json(['errors' => [sprintf('"%s" is already being created.', $dir)]], 409);
            }

            $job = wm_start_job(
                $config,
                'create',
                'Create '.$dir,
                $target,
                wm_create_command(wm_create_script(), $dir, $branch, ($input['npm'] ?? false) === true),
                (string) $config['repo_root']
            );

            wm_json(['job' => wm_job_summary($job)]);
        }

        $target = rtrim(trim((string) ($input['path'] ?? '')), '/');
        $action = wm_maintenance_actions()[(string) ($input['action'] ?? '')] ?? null;

        if (! wm_path_in($target, $allowedPaths)) {
            wm_json(['errors' => ['That path is not a worktree of this repository.']], 422);
        }
        if ($action === null || ! in_array($input['action'], wm_available_actions($target), true)) {
            wm_json(['errors' => ['That action does not apply to this worktree.']], 422);
        }

        wm_refuse_if_removing($state, $target);

        if (wm_running_job_for($config, $target) !== null) {
            wm_json(['errors' => [sprintf('A job is already running in "%s". Wait for it to finish.', basename($target))]], 409);
        }

        $job = wm_start_job($config, 'maintenance', $action['label'], $target, $action['argv'], (string) realpath($target));
        wm_json(['job' => wm_job_summary($job)]);

        // no break

    case $path === '/api/preview' && $method === 'GET':
        wm_json(['config' => wm_generate_config($state['services'], $config)]);

        // no break

    default:
        wm_json(['errors' => ['Unknown endpoint.']], 404);
}

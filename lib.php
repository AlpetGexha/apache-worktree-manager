<?php

declare(strict_types=1);

/**
 * Core helpers for the worktree manager.
 *
 * Functions here are side-effect free wherever practical so tests.php can
 * exercise them directly. Nothing in this file performs privileged writes or
 * restarts Apache — that is the job of the installed helper, whose paths are
 * baked in at install time rather than read from anything the app can write.
 */

/**
 * Built-in defaults, before auto-detection, config.php and the environment.
 *
 * @return array<string, mixed>
 */
function wm_default_config(): array
{
    return [
        'repo_root' => null,
        'apachectl' => null,
        'managed_conf' => null,
        'main_conf' => null,
        'backup_dir' => null,
        'helper_path' => '/usr/local/bin/worktree-apply',
        'port_start' => 8081,
        'port_end' => 8199,
        'docroot_suffix' => 'public',
        'server_name_pattern' => 'worktree-%s.local',
        'bind' => '0.0.0.0',
        'port' => 9999,
        'auth_token' => null,

        /*
         * Host names, besides IP addresses, localhost and this machine's own
         * name, that the manager may be opened under. Requests naming any
         * other host are refused, which defeats DNS rebinding.
         */
        'allowed_hosts' => [],
        'worktree_dir' => '.worktrees',

        /*
         * Directories a fresh worktree needs but git will not bring across,
         * because the project ignores them outright. Laravel's defaults; set to
         * an empty array for a project that needs none.
         */
        'writable_dirs' => [
            'bootstrap/cache',
            'storage/framework/cache/data',
            'storage/framework/sessions',
            'storage/framework/views',
            'storage/logs',
        ],

        /*
         * Mode applied to those directories. Apache usually runs as its own
         * account, so the checkout's owner alone is rarely enough.
         */
        'writable_mode' => '777',
    ];
}

/**
 * Well-known Apache layouts, most specific first.
 *
 * Each entry is [apachectl, main config, directory for the managed file].
 *
 * @return list<array{0: string, 1: string, 2: string}>
 */
function wm_apache_layouts(): array
{
    return [
        ['/opt/lampp/bin/apachectl', '/opt/lampp/etc/httpd.conf', '/opt/lampp/etc/extra'],
        ['/usr/sbin/apache2ctl', '/etc/apache2/apache2.conf', '/etc/apache2/conf-enabled'],
        ['/usr/sbin/apachectl', '/etc/httpd/conf/httpd.conf', '/etc/httpd/conf.d'],
        ['/usr/local/apache2/bin/apachectl', '/usr/local/apache2/conf/httpd.conf', '/usr/local/apache2/conf/extra'],
    ];
}

/**
 * Directories whose *.conf files Apache includes on its own, so the installer
 * must not add a second Include directive for them.
 *
 * @return list<string>
 */
function wm_auto_included_dirs(): array
{
    return ['conf-enabled', 'conf.d', 'sites-enabled'];
}

/**
 * Pick the Apache layout present on this machine.
 *
 * @return array{apachectl: string, main_conf: string, conf_dir: string}|null
 */
function wm_detect_apache(): ?array
{
    foreach (wm_apache_layouts() as [$apachectl, $mainConf, $confDir]) {
        if (is_executable($apachectl) && is_dir($confDir)) {
            return ['apachectl' => $apachectl, 'main_conf' => $mainConf, 'conf_dir' => $confDir];
        }
    }

    return null;
}

/**
 * Nearest enclosing git repository, walking up from a starting directory.
 *
 * $skip is ignored if found. The tool is often kept in its own repository
 * inside the project it manages, and that inner repository has no worktrees —
 * the interesting one is always further up.
 */
function wm_detect_repo_root(string $start, ?string $skip = null): ?string
{
    $dir = realpath($start) ?: $start;
    $skip = $skip !== null ? (realpath($skip) ?: $skip) : null;

    while ($dir !== '' && $dir !== '/') {
        if ((is_dir($dir.'/.git') || is_file($dir.'/.git')) && $dir !== $skip) {
            return $dir;
        }
        $dir = dirname($dir);
    }

    return null;
}

/**
 * Resolve configuration once: defaults, then auto-detection, then config.php,
 * then WM_-prefixed environment variables.
 *
 * @return array<string, mixed>
 */
function wm_config(?string $appDir = null): array
{
    static $cache = null;

    if ($cache !== null && $appDir === null) {
        return $cache;
    }

    $appDir ??= __DIR__;
    $config = wm_default_config();

    $apache = wm_detect_apache();
    if ($apache !== null) {
        $config['apachectl'] = $apache['apachectl'];
        $config['main_conf'] = $apache['main_conf'];
        $config['managed_conf'] = $apache['conf_dir'].'/httpd-worktrees.conf';
        $config['backup_dir'] = $apache['conf_dir'].'/worktree-manager-backups';
    }

    $config['repo_root'] = wm_detect_repo_root($appDir, $appDir);

    $file = $appDir.'/config.php';
    if (is_file($file)) {
        $overrides = require $file;
        if (is_array($overrides)) {
            $config = array_merge($config, array_filter(
                $overrides,
                static fn (mixed $v): bool => $v !== null
            ));
        }
    }

    foreach (array_keys(wm_default_config()) as $key) {
        $env = getenv('WM_'.strtoupper($key));

        if ($env === false || $env === '') {
            continue;
        }

        $config[$key] = match (true) {
            in_array($key, ['port_start', 'port_end', 'port'], true) => (int) $env,
            is_array(wm_default_config()[$key]) => array_values(array_filter(array_map('trim', explode(',', $env)))),
            default => $env,
        };
    }

    $config['app_dir'] = $appDir;
    $config['staged_conf'] = $appDir.'/generated/httpd-worktrees.conf';

    if ($appDir === __DIR__) {
        $cache = $config;
    }

    return $config;
}

/**
 * Human-readable problems with the resolved configuration.
 *
 * @param  array<string, mixed>  $config
 * @return list<string>
 */
function wm_config_problems(array $config): array
{
    $problems = [];

    if ($config['repo_root'] === null) {
        $problems[] = 'No git repository found. Set repo_root in config.php.';
    } elseif (! is_dir($config['repo_root'].'/.git') && ! is_file($config['repo_root'].'/.git')) {
        $problems[] = sprintf('repo_root is not a git repository: %s', $config['repo_root']);
    }

    if ($config['apachectl'] === null) {
        $problems[] = 'Apache not found. Set apachectl, managed_conf and main_conf in config.php.';
    } elseif (! is_executable($config['apachectl'])) {
        $problems[] = sprintf('apachectl is not executable: %s', $config['apachectl']);
    }

    if ($config['managed_conf'] === null) {
        $problems[] = 'No managed_conf path resolved. Set it in config.php.';
    } elseif (! is_dir(dirname($config['managed_conf']))) {
        $problems[] = sprintf('Directory for managed_conf does not exist: %s', dirname($config['managed_conf']));
    }

    if ($config['port_start'] > $config['port_end']) {
        $problems[] = 'port_start is greater than port_end.';
    }

    return $problems;
}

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
 * Deleting a worktree's folder without `git worktree remove` leaves the entry
 * in place, marked prunable. Such a worktree cannot be served — its files are
 * gone — so the flag is carried through rather than dropped.
 *
 * @return list<array{path: string, branch: string, name: string, prunable: bool}>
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
            $current['prunable'] = false;
        } elseif (str_starts_with($line, 'branch ')) {
            $current['branch'] = preg_replace('#^refs/heads/#', '', substr($line, 7)) ?? '';
        } elseif ($line === 'detached') {
            $current['branch'] = '(detached)';
        } elseif ($line === 'prunable' || str_starts_with($line, 'prunable ')) {
            $current['prunable'] = true;
        }
    }

    if (isset($current['path'])) {
        $worktrees[] = $current;
    }

    return $worktrees;
}

/**
 * True when a value is safe to place inside an Apache directive.
 *
 * The generated config is installed and loaded by root, so a newline or quote
 * reaching it would let a caller inject arbitrary directives. Values are
 * rejected at validation rather than escaped, because no legitimate worktree
 * path or name needs these characters.
 */
function wm_is_safe_for_config(string $value): bool
{
    return preg_match('/[\x00-\x1f"\\\\]/', $value) !== 1;
}

/**
 * Document root Apache serves for a worktree.
 *
 * @param  array<string, mixed>  $config
 */
function wm_docroot(string $path, array $config): string
{
    $path = rtrim($path, '/');
    $suffix = trim((string) $config['docroot_suffix'], '/');

    return $suffix === '' ? $path : $path.'/'.$suffix;
}

/**
 * Build the complete Apache config the app owns: Listen directives first, then
 * one VirtualHost per running service. Regenerated in full on every apply.
 *
 * Stopped services are omitted entirely — they keep their entry in services.json
 * so the port stays reserved and the service can be started again, but Apache
 * neither binds the port nor serves the vhost.
 *
 * @param  list<array{id: string, name: string, path: string, port: int, enabled?: bool}>  $services
 * @param  array<string, mixed>  $config
 */
function wm_generate_config(array $services, array $config): string
{
    $out = "# Managed by worktree-manager. DO NOT EDIT BY HAND.\n";
    $out .= "# Regenerated in full on every apply; manual changes are lost.\n";
    $out .= "# Listen directives live here too, so the main config must not repeat them.\n\n";

    $stopped = array_values(array_filter(
        $services,
        static fn (array $s): bool => ($s['enabled'] ?? true) === false
    ));

    $running = array_values(array_filter(
        $services,
        static fn (array $s): bool => ($s['enabled'] ?? true) !== false
    ));

    foreach ($stopped as $service) {
        $out .= sprintf(
            "# %s is stopped (port %d reserved, not bound).\n",
            wm_slug($service['name']),
            $service['port']
        );
    }
    if ($stopped !== []) {
        $out .= "\n";
    }

    if ($running === []) {
        return $out."# No running worktree services.\n";
    }

    usort($running, static fn (array $a, array $b): int => $a['port'] <=> $b['port']);

    foreach ($running as $service) {
        $out .= 'Listen '.$service['port']."\n";
    }
    $out .= "\n";

    foreach ($running as $service) {
        // Defence in depth: validation rejects these, so reaching this is a bug.
        if (! wm_is_safe_for_config($service['path'])) {
            throw new RuntimeException('Refusing to write unsafe path into Apache config.');
        }

        $docRoot = wm_docroot($service['path'], $config);
        $id = wm_slug($service['id']);
        $serverName = sprintf((string) $config['server_name_pattern'], $id);

        $out .= sprintf("# %s -> port %d\n", $id, $service['port']);
        $out .= sprintf("<VirtualHost *:%d>\n", $service['port']);
        $out .= "    ServerAdmin webmaster@localhost\n";
        $out .= sprintf("    DocumentRoot \"%s\"\n", $docRoot);
        $out .= sprintf("    ServerName %s\n", $serverName);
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
 * Import services from an existing config so first run adopts what is already
 * being served instead of wiping it.
 *
 * @param  array<string, mixed>  $config
 * @return list<array{id: string, name: string, path: string, port: int, enabled: bool}>
 */
function wm_import_config(string $conf, array $config): array
{
    $services = [];
    $suffix = trim((string) $config['docroot_suffix'], '/');

    if (! preg_match_all('/<VirtualHost\s+\*:(\d+)>(.*?)<\/VirtualHost>/s', $conf, $matches, PREG_SET_ORDER)) {
        return [];
    }

    foreach ($matches as $match) {
        if (! preg_match('/DocumentRoot\s+"?([^"\n]+)"?/', $match[2], $docMatch)) {
            continue;
        }

        $path = rtrim(trim($docMatch[1]), '/');
        if ($suffix !== '') {
            $path = preg_replace('#/'.preg_quote($suffix, '#').'$#', '', $path) ?? $path;
        }

        $name = basename($path);

        $services[] = [
            'id' => wm_slug($name),
            'name' => $name,
            'path' => $path,
            'port' => (int) $match[1],
            'enabled' => true,
        ];
    }

    return $services;
}

/**
 * Lowest unused port in range, skipping ports taken by existing services, or
 * null when every port is taken.
 *
 * A full range is a normal state, not an error: the page must still load so a
 * service can be deleted or moved to free a port.
 *
 * @param  list<array{port: int, ...}>  $services
 */
function wm_next_free_port(array $services, int $start, int $end): ?int
{
    $taken = array_column($services, 'port');

    for ($port = $start; $port <= $end; $port++) {
        if (! in_array($port, $taken, true)) {
            return $port;
        }
    }

    return null;
}

/**
 * Write the config the helper will install, or say why it could not be written.
 *
 * The helper installs whatever file it finds, so a failed or short write must
 * stop Apply: otherwise it installs the config staged by an earlier apply and
 * reports success.
 */
function wm_stage_config(string $file, string $conf): ?string
{
    $dir = dirname($file);

    if (! is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    if (@file_put_contents($file, $conf) !== strlen($conf)) {
        return sprintf('Could not write %s, so nothing was applied. Check that %s is writable by this app.', $file, $dir);
    }

    return null;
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
 * Validate one service against its siblings and the set of real worktrees.
 *
 * $allowedPaths is the authority on which directories may be served. Restricting
 * to paths git reports as worktrees is what stops a caller from pointing a
 * DocumentRoot — or the .env rewrite — at an arbitrary directory.
 *
 * @param  array{id?: string, name?: string, path?: string, port?: int}  $service
 * @param  list<array{id: string, name: string, path: string, port: int}>  $others
 * @param  array<string, mixed>  $config
 * @param  list<string>  $allowedPaths
 * @return list<string> Human-readable errors; empty means valid.
 */
function wm_validate(array $service, array $others, array $config, array $allowedPaths): array
{
    $errors = [];

    $name = trim((string) ($service['name'] ?? ''));
    if ($name === '') {
        $errors[] = 'Name is required.';
    } elseif (wm_slug($name) === '') {
        $errors[] = 'Name must contain at least one letter or digit.';
    }

    $port = (int) ($service['port'] ?? 0);
    if ($port < $config['port_start'] || $port > $config['port_end']) {
        $errors[] = sprintf('Port must be between %d and %d.', $config['port_start'], $config['port_end']);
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

        return $errors;
    }

    if (! wm_is_safe_for_config($path) || ! wm_is_safe_for_config($name)) {
        $errors[] = 'Name and path cannot contain quotes, backslashes or control characters.';

        return $errors;
    }

    $real = realpath($path);
    if ($real === false) {
        $errors[] = sprintf('Path does not exist: %s', $path);

        return $errors;
    }

    if (! in_array($real, array_map(
        static fn (string $p): string => realpath($p) ?: $p,
        $allowedPaths
    ), true)) {
        $errors[] = 'That path is not a worktree of this repository. Only worktrees git knows about can be served.';

        return $errors;
    }

    $docroot = wm_docroot($real, $config);
    if (! is_dir($docroot)) {
        $errors[] = sprintf('No %s/ directory inside %s.', $config['docroot_suffix'], $real);
    }

    return $errors;
}

/**
 * True when a string is acceptable as a git branch name.
 *
 * Follows git-check-ref-format: space, ~ ^ : ? * [ \ and control characters are
 * illegal in a ref. Characters git does allow but a shell would interpret —
 * parentheses, &, ; and friends — are kept, because real branches use them;
 * wm_shell_quote handles those when the command is built.
 *
 * The single quote is the one exception: it is the quoting character, so a
 * branch containing it could not be embedded unambiguously.
 */
function wm_is_safe_branch(string $branch): bool
{
    if ($branch === '' || strlen($branch) > 200) {
        return false;
    }

    if (preg_match('/[\x00-\x20\x7f~^:?*\[\\\\\']/', $branch) === 1) {
        return false;
    }

    if (str_contains($branch, '..') || str_contains($branch, '//')) {
        return false;
    }

    if (str_starts_with($branch, '-') || str_starts_with($branch, '/') || str_ends_with($branch, '/')) {
        return false;
    }

    return ! str_ends_with($branch, '.lock');
}

/**
 * Quote a value for a shell, but only when it actually needs it.
 *
 * Keeps the generated command readable in the common case and correct in the
 * awkward one, e.g. a branch called Changes-For-Ticket-(RACI).
 */
function wm_shell_quote(string $value): string
{
    return preg_match('#^[A-Za-z0-9._/-]+$#', $value) === 1 ? $value : "'".$value."'";
}

/**
 * True when a string is acceptable as a worktree directory name.
 */
function wm_is_safe_dirname(string $dir): bool
{
    return preg_match('/^[A-Za-z0-9._-]{1,100}$/', $dir) === 1 && ! str_contains($dir, '..');
}

/**
 * Work out how `git worktree add` must treat a branch.
 *
 * Whether -b is correct is decided entirely by whether the branch already
 * exists, so this is derived rather than asked. Getting it wrong is a hard
 * failure either way: -b on an existing branch is "a branch named X already
 * exists", and omitting it for a name git has never seen cannot resolve.
 *
 * @param  list<string>  $localBranches  Every local branch name
 * @param  list<string>  $checkedOut  Branches already in a worktree
 * @return array{exists: bool, checked_out: bool, create: bool}
 */
function wm_resolve_branch_mode(string $branch, array $localBranches, array $checkedOut): array
{
    $exists = in_array($branch, $localBranches, true);

    return [
        'exists' => $exists,
        'checked_out' => in_array($branch, $checkedOut, true),
        'create' => ! $exists,
    ];
}

/**
 * Build the shell command that creates a worktree and prepares it for serving.
 *
 * This tool does not run it — creating worktrees stays in the user's hands. The
 * command is chained with && so a failing step stops the rest.
 *
 * @param  array{env?: bool, composer?: bool, npm?: bool, key?: bool}  $steps
 * @param  array<string, mixed>  $config
 */
function wm_worktree_command(string $branch, string $dir, bool $newBranch, array $steps, array $config): string
{
    $relative = trim((string) $config['worktree_dir'], '/').'/'.$dir;

    $lines = ['cd '.rtrim((string) $config['repo_root'], '/')];

    $lines[] = $newBranch
        ? sprintf('git worktree add %s -b %s', $relative, wm_shell_quote($branch))
        : sprintf('git worktree add %s %s', $relative, wm_shell_quote($branch));

    // Before composer: its post-autoload-dump hook runs artisan, which refuses
    // to start without bootstrap/cache.
    //
    // Run in a subshell from inside the worktree. Prefixing every path instead
    // would repeat the worktree path ten times and wrap unreadably; the parens
    // keep the caller's working directory untouched.
    if (($steps['dirs'] ?? false) && ($config['writable_dirs'] ?? []) !== []) {
        $dirs = implode(' ', array_map(
            static fn (string $dir): string => trim($dir, '/'),
            (array) $config['writable_dirs']
        ));

        $lines[] = sprintf(
            '(cd %s && mkdir -p %s && chmod -R %s %s)',
            $relative,
            $dirs,
            $config['writable_mode'],
            $dirs
        );
    }

    if ($steps['env'] ?? false) {
        $lines[] = sprintf('cp .env %s/.env', $relative);
    }

    if ($steps['composer'] ?? false) {
        $lines[] = sprintf('composer install --working-dir=%s', $relative);
    }

    if ($steps['key'] ?? false) {
        $lines[] = sprintf('php %s/artisan key:generate', $relative);
    }

    if ($steps['npm'] ?? false) {
        $lines[] = sprintf('npm --prefix %s install', $relative);
        $lines[] = sprintf('npm --prefix %s run build', $relative);
    }

    return implode(" && \\\n  ", $lines);
}

/**
 * Local branches that are not already checked out in a worktree.
 *
 * @param  string  $branchList  Output of `git branch --format=%(refname:short)`
 * @param  list<string>  $checkedOut  Branch names git reports for existing worktrees
 * @return list<string>
 */
function wm_available_branches(string $branchList, array $checkedOut): array
{
    $branches = [];

    foreach (explode("\n", $branchList) as $line) {
        $name = trim($line);

        if ($name === '' || in_array($name, $checkedOut, true) || ! wm_is_safe_branch($name)) {
            continue;
        }

        $branches[] = $name;
    }

    sort($branches);

    return array_values(array_unique($branches));
}

/**
 * True when something is already listening on the port.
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
 * True when the given config text binds this port.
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

    foreach (explode("\n", (string) $output) as $line) {
        if (preg_match('/^\d+:\s+(\S+)\s+inet\s+(\d+\.\d+\.\d+\.\d+)/', $line, $match)) {
            if (str_starts_with($match[1], 'tailscale') || str_starts_with($match[1], 'docker')) {
                continue;
            }

            return $match[2];
        }
    }

    return '127.0.0.1';
}

/**
 * Why a worktree may not be removed, or null when it may.
 *
 * Removing deletes the folder, so the bar is high: the path must be a worktree
 * git reports for this repository (never the main checkout), and any service
 * still serving it must be stopped first, so a running preview cannot vanish
 * from under someone using it.
 *
 * Stopped is not enough: Apache keeps serving a stopped service until Apply,
 * so a path the live config still names is refused too.
 *
 * @param  list<array{path: string, enabled?: bool, ...}>  $services
 * @param  list<string>  $allowedPaths  Worktrees git reports, main checkout excluded
 * @param  list<string>  $servedPaths  DocumentRoots in the config Apache is running
 * @param  list<string>  $removingPaths  Worktrees another request is removing
 */
function wm_removal_blocker(
    string $path,
    array $services,
    array $allowedPaths,
    ?string $repoRoot,
    array $servedPaths = [],
    array $removingPaths = [],
): ?string {
    $path = rtrim(trim($path), '/');

    if ($path === '' || ! wm_is_safe_for_config($path)) {
        return 'That is not a valid worktree path.';
    }

    $real = realpath($path) ?: $path;

    if ($repoRoot !== null && $real === (realpath($repoRoot) ?: $repoRoot)) {
        return 'The main checkout cannot be removed.';
    }

    $allowed = array_map(static fn (string $p): string => realpath($p) ?: rtrim($p, '/'), $allowedPaths);

    if (! in_array($real, $allowed, true)) {
        return 'That path is not a worktree of this repository.';
    }

    foreach ($allowed as $other) {
        if (str_starts_with($other, $real.'/')) {
            return sprintf('"%s" contains the worktree %s, which removing it would delete too. Remove that one first.', basename($real), $other);
        }
    }

    foreach ($services as $service) {
        $servicePath = realpath((string) $service['path']) ?: rtrim((string) $service['path'], '/');

        if ($servicePath === $real && ($service['enabled'] ?? true) !== false) {
            return sprintf('"%s" is still running. Stop it before removing the worktree.', $service['name'] ?? basename($real));
        }
    }

    if (wm_path_in($real, $removingPaths)) {
        return sprintf('"%s" is already being removed.', basename($real));
    }

    if (wm_path_served($real, $servedPaths)) {
        return sprintf(
            'Apache still serves "%s". Apply changes to stop it, or delete its vhost if you added one by hand, before removing the worktree.',
            basename($real)
        );
    }

    return null;
}

/**
 * True when $path names the same folder as one of $paths, symlinks and trailing slashes aside.
 *
 * @param  list<string>  $paths
 */
function wm_path_in(string $path, array $paths): bool
{
    $path = realpath($path) ?: rtrim($path, '/');

    foreach ($paths as $candidate) {
        if ((realpath($candidate) ?: rtrim($candidate, '/')) === $path) {
            return true;
        }
    }

    return false;
}

/**
 * True when Apache serves $path or a folder inside it, given its DocumentRoots.
 *
 * @param  list<string>  $documentRoots
 */
function wm_path_served(string $path, array $documentRoots): bool
{
    $path = realpath($path) ?: rtrim($path, '/');

    foreach ($documentRoots as $root) {
        $root = realpath($root) ?: rtrim($root, '/');

        if ($root === $path || str_starts_with($root, $path.'/')) {
            return true;
        }
    }

    return false;
}

/**
 * Every DocumentRoot in an Apache config file and the files it includes.
 *
 * Covers vhosts added by hand as well as the managed file, so a worktree Apache
 * serves from anywhere in its config counts as served. Unreadable files are
 * skipped; relative Include paths resolve against ServerRoot.
 *
 * @param  array<string, true>  $seen  Files already read, to stop include loops
 * @return list<string>
 */
function wm_conf_document_roots(string $file, ?string $serverRoot = null, array &$seen = [], int $depth = 0): array
{
    $real = realpath($file);

    if ($real === false || isset($seen[$real]) || $depth > 8 || ! is_readable($real)) {
        return [];
    }

    $seen[$real] = true;
    $roots = [];

    // Apache reads every file in an included directory and its subdirectories.
    if (is_dir($real)) {
        foreach (glob($real.'/*') ?: [] as $entry) {
            array_push($roots, ...wm_conf_document_roots($entry, $serverRoot, $seen, $depth + 1));
        }

        return $roots;
    }

    foreach (preg_split('/\R/', (string) file_get_contents($real)) ?: [] as $line) {
        if (! preg_match('/^\s*(ServerRoot|DocumentRoot|Include|IncludeOptional)\s+"?([^"]+?)"?\s*$/i', $line, $match)) {
            continue;
        }

        $directive = strtolower($match[1]);
        $value = $match[2];

        if ($directive === 'serverroot') {
            $serverRoot ??= rtrim($value, '/');
        } elseif ($directive === 'documentroot') {
            $roots[] = rtrim($value, '/');
        } else {
            $pattern = str_starts_with($value, '/') ? $value : ($serverRoot ?? dirname($real)).'/'.$value;

            foreach (glob($pattern) ?: [] as $included) {
                array_push($roots, ...wm_conf_document_roots($included, $serverRoot, $seen, $depth + 1));
            }
        }
    }

    return $roots;
}

/**
 * True when worktrees may be removed by this request.
 *
 * Removal deletes uncommitted work, so without an auth_token it is allowed
 * only from this machine: over loopback, or from one of its own addresses,
 * which is where a browser on this machine comes from when it opens the LAN IP.
 *
 * @param  list<string>  $ownAddresses
 */
function wm_removal_allowed(?string $authToken, string $remoteAddr, array $ownAddresses = []): bool
{
    if ($authToken !== null && $authToken !== '') {
        return true;
    }

    $addr = strtolower($remoteAddr);
    $addr = str_starts_with($addr, '::ffff:') ? substr($addr, 7) : $addr;

    return $addr === '::1'
        || str_starts_with($addr, '127.')
        || ($addr !== '' && in_array($addr, array_map('strtolower', $ownAddresses), true));
}

/**
 * Every address assigned to this machine's interfaces.
 *
 * @return list<string>
 */
function wm_own_addresses(): array
{
    preg_match_all('/\binet6?\s+([0-9a-f.:]+)/i', (string) @shell_exec('ip -o addr show 2>/dev/null'), $matches);

    return $matches[1];
}

/**
 * True when the Host header names this manager rather than some other site.
 *
 * Under DNS rebinding an attacker's own domain resolves to this machine and the
 * browser sends that domain as Host. Only IP addresses, localhost, this
 * machine's own name and configured names are accepted.
 *
 * @param  list<string>  $allowedHosts
 */
function wm_host_allowed(string $host, array $allowedHosts, string $machineName): bool
{
    $host = strtolower(trim($host));
    $name = preg_match('/^\[(.+)\](:\d+)?$/', $host, $match) === 1
        ? $match[1]
        : (string) preg_replace('/:\d+$/', '', $host);

    if ($name === '') {
        return false;
    }

    if (filter_var($name, FILTER_VALIDATE_IP) !== false || $name === 'localhost' || str_ends_with($name, '.localhost')) {
        return true;
    }

    $machineName = strtolower($machineName);
    $accepted = array_map('strtolower', [...$allowedHosts, $machineName, explode('.', $machineName)[0]]);

    return in_array($name, array_filter($accepted), true);
}

/**
 * The first folder under $path this process cannot delete, or null when there is none.
 *
 * git worktree remove deletes as it goes, so a folder Apache created (owned by
 * another user, typically under storage/ or bootstrap/cache) would stop it
 * halfway and leave a broken worktree. Checking first keeps removal all or nothing.
 */
function wm_unremovable_dir(string $path): ?string
{
    $found = trim((string) @shell_exec(
        'find '.escapeshellarg($path).' -type d \\( ! -readable -o ! -executable -o \\( ! -writable ! -empty \\) \\) -print -quit 2>/dev/null'
    ));

    return $found === '' ? null : $found;
}

/**
 * Why a state-changing API request must be refused as cross-site, or null to allow it.
 *
 * A JSON Content-Type cannot be sent cross-site without a CORS preflight, which
 * this server never grants, so a form on another site cannot reach the API.
 * A browser that sends Origin must also name this host.
 */
function wm_cross_site_blocker(?string $contentType, ?string $origin, string $host): ?string
{
    if (! str_starts_with(strtolower(trim((string) $contentType)), 'application/json')) {
        return 'Requests that change anything must be sent as application/json.';
    }

    if ($origin === null || $origin === '') {
        return null;
    }

    $parts = parse_url($origin);
    $originHost = isset($parts['host'])
        ? $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '')
        : null;

    return strcasecmp((string) $originHost, $host) === 0
        ? null
        : 'Cross-site request refused.';
}

/**
 * True when `git worktree remove` refused only because the worktree has local changes.
 *
 * That refusal is the one worth offering a forced retry for: it protects work
 * that exists nowhere else. Any other failure (locked, permissions) is reported as is.
 */
function wm_remove_needs_force(string $gitOutput): bool
{
    return str_contains($gitOutput, 'contains modified or untracked files')
        || str_contains($gitOutput, 'use --force to delete it');
}

/**
 * Human-readable size from a count of KiB, as `du -sk` reports it.
 */
function wm_format_kib(int $kib): string
{
    $units = ['KB', 'MB', 'GB', 'TB'];
    $size = (float) $kib;
    $unit = 0;

    while ($size >= 1024 && $unit < count($units) - 1) {
        $size /= 1024;
        $unit++;
    }

    return ($unit === 0 ? (string) (int) $size : number_format($size, 1)).' '.$units[$unit];
}

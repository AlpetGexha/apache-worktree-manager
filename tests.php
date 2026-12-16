<?php

declare(strict_types=1);

/**
 * Assertions over lib.php.
 *
 *     php tests.php
 *
 * No framework: this tool has no dependencies and the test suite should not add
 * any. Exits non-zero on failure so CI can use it directly.
 */

require __DIR__.'/lib.php';

$passed = 0;
$failed = 0;
$group = '';

function group(string $name): void
{
    global $group;
    $group = $name;
    echo "\n$name\n";
}

function check(string $label, callable $test): void
{
    global $passed, $failed;

    try {
        $test();
        $passed++;
        echo "  ok   $label\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  FAIL $label\n       {$e->getMessage()}\n";
    }
}

function assertSame(mixed $expected, mixed $actual, string $note = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            '%sexpected %s, got %s',
            $note !== '' ? $note.': ' : '',
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

function assertContains(string $needle, string $haystack): void
{
    if (! str_contains($haystack, $needle)) {
        throw new RuntimeException("missing substring: $needle");
    }
}

function assertThrows(callable $fn): void
{
    try {
        $fn();
    } catch (Throwable) {
        return;
    }

    throw new RuntimeException('expected an exception, none thrown');
}

/** Config stub so tests never depend on the host's Apache layout. */
function testConfig(array $overrides = []): array
{
    return array_merge(wm_default_config(), [
        'port_start' => 8081,
        'port_end' => 8199,
        'docroot_suffix' => 'public',
        'server_name_pattern' => 'worktree-%s.local',
    ], $overrides);
}

$cfg = testConfig();

// ---------------------------------------------------------------------------

group('wm_slug');
check('lowercases and hyphenates', fn () => assertSame('kfc-contract-and-shift', wm_slug('KFC-Contract-and-shift')));
check('collapses runs of separators', fn () => assertSame('a-b', wm_slug('a___///b')));
check('trims leading and trailing hyphens', fn () => assertSame('feature-x', wm_slug('--feature/x--')));
check('returns empty for symbol-only input', fn () => assertSame('', wm_slug('///')));

group('wm_parse_worktrees');
$porcelain = <<<'TXT'
worktree /repo
HEAD 65854faf
branch refs/heads/develop

worktree /repo/.worktrees/feature
HEAD 48a1ff9e
branch refs/heads/feature

worktree /repo/.worktrees/loose
HEAD abc1234
detached

TXT;
$parsed = wm_parse_worktrees($porcelain);
check('finds every worktree', fn () => assertSame(3, count($parsed)));
check('strips refs/heads/ from branch', fn () => assertSame('develop', $parsed[0]['branch']));
check('derives name from path', fn () => assertSame('feature', $parsed[1]['name']));
check('marks detached heads', fn () => assertSame('(detached)', $parsed[2]['branch']));
check('handles empty input', fn () => assertSame([], wm_parse_worktrees('')));
check('handles a missing trailing blank line', function () {
    $result = wm_parse_worktrees("worktree /a\nbranch refs/heads/main");
    assertSame(1, count($result));
    assertSame('main', $result[0]['branch']);
});
check('marks a worktree prunable when git says so', function () {
    // Deleting the folder by hand leaves the entry behind, flagged like this.
    $result = wm_parse_worktrees(
        "worktree /a\nbranch refs/heads/gone\nprunable gitdir file points to non-existent location\n"
    );
    assertSame(true, $result[0]['prunable']);
    assertSame('gone', $result[0]['branch'], 'the branch is still reported');
});
check('marks prunable with no reason given', fn () => assertSame(
    true,
    wm_parse_worktrees("worktree /a\nprunable\n")[0]['prunable']
));
check('a healthy worktree is not prunable', fn () => assertSame(
    false,
    wm_parse_worktrees("worktree /a\nbranch refs/heads/main\n")[0]['prunable']
));
check('the flag does not leak to the next worktree', function () {
    $result = wm_parse_worktrees("worktree /a\nprunable\n\nworktree /b\nbranch refs/heads/ok\n");
    assertSame(true, $result[0]['prunable']);
    assertSame(false, $result[1]['prunable']);
});

group('wm_is_safe_for_config');
check('accepts an ordinary path', fn () => assertSame(true, wm_is_safe_for_config('/var/www/my-app')));
check('rejects a double quote', fn () => assertSame(false, wm_is_safe_for_config('/var/"www')));
check('rejects a backslash', fn () => assertSame(false, wm_is_safe_for_config('/var\\www')));
check('rejects a newline', fn () => assertSame(false, wm_is_safe_for_config("/var/www\nListen 22")));
check('rejects a null byte', fn () => assertSame(false, wm_is_safe_for_config("/var/www\0")));

group('wm_docroot');
check('appends the suffix', fn () => assertSame('/srv/app/public', wm_docroot('/srv/app', $cfg)));
check('does not double a trailing slash', fn () => assertSame('/srv/app/public', wm_docroot('/srv/app/', $cfg)));
check('serves the root when suffix is empty', fn () => assertSame(
    '/srv/app',
    wm_docroot('/srv/app/', testConfig(['docroot_suffix' => '']))
));
check('honours a custom suffix', fn () => assertSame(
    '/srv/app/web',
    wm_docroot('/srv/app', testConfig(['docroot_suffix' => 'web']))
));

group('wm_generate_config');
$services = [
    ['id' => 'beta', 'name' => 'Beta', 'path' => '/srv/beta', 'port' => 8090],
    ['id' => 'alpha', 'name' => 'Alpha', 'path' => '/srv/alpha/', 'port' => 8081],
];
$config = wm_generate_config($services, $cfg);
check('emits a Listen line per service', function () use ($config) {
    assertContains("Listen 8081\n", $config);
    assertContains("Listen 8090\n", $config);
});
check('puts all Listen lines before the first VirtualHost', function () use ($config) {
    assertSame(true, strrpos($config, 'Listen ') < strpos($config, '<VirtualHost'));
});
check('appends the docroot suffix', fn () => assertContains('DocumentRoot "/srv/alpha/public"', $config));
check('does not double the slash on trailing-slash paths', fn () => assertSame(false, str_contains($config, '//public')));
check('applies the ServerName pattern', fn () => assertContains('ServerName worktree-alpha.local', $config));
check('honours a custom ServerName pattern', fn () => assertContains(
    'ServerName alpha.test',
    wm_generate_config($services, testConfig(['server_name_pattern' => '%s.test']))
));
check('sorts services by port', function () use ($config) {
    assertSame(true, strpos($config, '<VirtualHost *:8081>') < strpos($config, '<VirtualHost *:8090>'));
});
check('produces balanced VirtualHost blocks', function () use ($config) {
    assertSame(substr_count($config, '<VirtualHost'), substr_count($config, '</VirtualHost>'));
});
check('emits no Listen for an empty list', function () use ($cfg) {
    $empty = wm_generate_config([], $cfg);
    assertSame(0, preg_match('/^Listen \d+/m', $empty));
    assertContains('No running worktree services', $empty);
});
check('refuses to write an unsafe path', fn () => assertThrows(fn () => wm_generate_config(
    [['id' => 'x', 'name' => 'X', 'path' => "/srv/x\"\nListen 22", 'port' => 8081]],
    $cfg
)));
check('slugs the name used in comments so it cannot inject', function () use ($cfg) {
    $out = wm_generate_config(
        [['id' => 'x', 'name' => "X\nListen 22", 'path' => '/srv/x', 'port' => 8081, 'enabled' => false]],
        $cfg
    );
    assertSame(0, preg_match('/^Listen 22/m', $out));
});

group('wm_generate_config — stopped services');
$mixed = [
    ['id' => 'up', 'name' => 'Up', 'path' => '/srv/up', 'port' => 8081, 'enabled' => true],
    ['id' => 'down', 'name' => 'Down', 'path' => '/srv/down', 'port' => 8082, 'enabled' => false],
];
$mixedConfig = wm_generate_config($mixed, $cfg);
check('omits the Listen line for a stopped service', function () use ($mixedConfig) {
    assertContains("Listen 8081\n", $mixedConfig);
    assertSame(0, preg_match('/^Listen 8082/m', $mixedConfig));
});
check('omits the VirtualHost for a stopped service', function () use ($mixedConfig) {
    assertContains('<VirtualHost *:8081>', $mixedConfig);
    assertSame(false, str_contains($mixedConfig, '<VirtualHost *:8082>'));
});
check('records the stopped service as a comment', fn () => assertContains(
    '# down is stopped (port 8082 reserved, not bound).',
    $mixedConfig
));
check('treats a missing enabled key as running', fn () => assertContains(
    "Listen 8081\n",
    wm_generate_config([['id' => 'a', 'name' => 'A', 'path' => '/srv/a', 'port' => 8081]], $cfg)
));
check('emits no Listen when every service is stopped', function () use ($cfg) {
    $allDown = wm_generate_config([
        ['id' => 'a', 'name' => 'A', 'path' => '/srv/a', 'port' => 8081, 'enabled' => false],
    ], $cfg);
    assertSame(0, preg_match('/^Listen \d+/m', $allDown));
    assertContains('No running worktree services', $allDown);
});

group('wm_import_config');
$existing = <<<'CONF'
<VirtualHost *:8082>
    DocumentRoot "/repo/.worktrees/Feature-A/public"
    ServerName worktree-feature-a.local
</VirtualHost>

<VirtualHost *:8083>
    DocumentRoot "/repo/.worktrees/Feature-B/public"
</VirtualHost>
CONF;
$imported = wm_import_config($existing, $cfg);
check('imports every vhost', fn () => assertSame(2, count($imported)));
check('reads the port', fn () => assertSame(8082, $imported[0]['port']));
check('strips the docroot suffix back to the worktree root', fn () => assertSame(
    '/repo/.worktrees/Feature-A',
    $imported[0]['path']
));
check('slugs the id from the directory name', fn () => assertSame('feature-b', $imported[1]['id']));
check('marks imported services as running', fn () => assertSame(true, $imported[0]['enabled']));
check('returns empty for a config with no vhosts', fn () => assertSame([], wm_import_config('# nothing', $cfg)));
check('round-trips through generate', fn () => assertSame(
    $imported,
    wm_import_config(wm_generate_config($imported, $cfg), $cfg)
));
check('respects a custom docroot suffix', function () {
    $webCfg = testConfig(['docroot_suffix' => 'web']);
    $result = wm_import_config("<VirtualHost *:8081>\nDocumentRoot \"/srv/a/web\"\n</VirtualHost>", $webCfg);
    assertSame('/srv/a', $result[0]['path']);
});

group('wm_next_free_port');
check('returns the range start when nothing is taken', fn () => assertSame(8081, wm_next_free_port([], 8081, 8199)));
check('skips taken ports', fn () => assertSame(8083, wm_next_free_port([['port' => 8081], ['port' => 8082]], 8081, 8199)));
check('fills a gap rather than appending', fn () => assertSame(8082, wm_next_free_port([['port' => 8081], ['port' => 8083]], 8081, 8199)));
check('honours a custom range start', fn () => assertSame(9000, wm_next_free_port([], 9000, 9100)));
check('returns null when the range is exhausted', fn () => assertSame(
    null,
    wm_next_free_port([['port' => 8081]], 8081, 8081)
));

group('wm_rewrite_app_url');
check('replaces a quoted APP_URL', fn () => assertContains(
    'APP_URL="http://10.0.0.1:8090"',
    wm_rewrite_app_url("APP_NAME=x\nAPP_URL=\"http://old:1\"\nDB=y\n", 'http://10.0.0.1:8090')
));
check('replaces an unquoted APP_URL', fn () => assertSame(
    "APP_URL=\"http://new:2\"\n",
    wm_rewrite_app_url("APP_URL=http://old\n", 'http://new:2')
));
check('preserves surrounding lines', function () {
    $result = wm_rewrite_app_url("A=1\nAPP_URL=http://old\nB=2\n", 'http://new');
    assertContains("A=1\n", $result);
    assertContains("B=2\n", $result);
});
check('appends when APP_URL is absent', fn () => assertContains(
    "APP_URL=\"http://new\"\n",
    wm_rewrite_app_url("APP_NAME=x\n", 'http://new')
));
check('leaves a commented APP_URL alone and appends', function () {
    $result = wm_rewrite_app_url("# APP_URL=http://old\n", 'http://new');
    assertContains('# APP_URL=http://old', $result);
    assertContains('APP_URL="http://new"', $result);
});
check('replaces only the first APP_URL', function () {
    $result = wm_rewrite_app_url("APP_URL=http://a\nAPP_URL=http://b\n", 'http://new');
    assertSame(1, substr_count($result, 'http://new'));
    assertContains('APP_URL=http://b', $result);
});

group('wm_config_has_listen');
$liveConf = "# header\nListen 8081\nListen 8083\n";
check('finds a bound port', fn () => assertSame(true, wm_config_has_listen($liveConf, 8081)));
check('does not find an unbound port', fn () => assertSame(false, wm_config_has_listen($liveConf, 8082)));
check('does not match a port as a prefix', fn () => assertSame(false, wm_config_has_listen("Listen 80811\n", 8081)));
check('does not match inside a comment', fn () => assertSame(false, wm_config_has_listen("# Listen 8090\n", 8090)));
check('tolerates leading whitespace', fn () => assertSame(true, wm_config_has_listen("   Listen 8090\n", 8090)));
check('returns false for an empty config', fn () => assertSame(false, wm_config_has_listen('', 8081)));

group('wm_validate');
$tmp = sys_get_temp_dir().'/wm-test-'.getmypid();
$allowed = $tmp.'/allowed';
$outside = $tmp.'/outside';
@mkdir($allowed.'/public', 0777, true);
@mkdir($outside.'/public', 0777, true);
@mkdir($tmp.'/nodocroot', 0777, true);

$allowList = [$allowed, $tmp.'/nodocroot'];
$others = [['id' => 'alpha', 'name' => 'Alpha', 'path' => '/srv/alpha', 'port' => 8081]];

check('accepts a valid service', fn () => assertSame([], wm_validate(
    ['name' => 'Beta', 'path' => $allowed, 'port' => 8082], $others, $cfg, $allowList
)));
check('rejects a duplicate port', function () use ($others, $allowed, $cfg, $allowList) {
    assertContains('already used by "Alpha"', implode(' ', wm_validate(
        ['name' => 'Beta', 'path' => $allowed, 'port' => 8081], $others, $cfg, $allowList
    )));
});
check('rejects a duplicate name', function () use ($others, $allowed, $cfg, $allowList) {
    assertContains('already exists', implode(' ', wm_validate(
        ['name' => 'alpha', 'path' => $allowed, 'port' => 8082], $others, $cfg, $allowList
    )));
});
check('rejects a port outside the range', function () use ($others, $allowed, $cfg, $allowList) {
    assertContains('Port must be between', implode(' ', wm_validate(
        ['name' => 'Beta', 'path' => $allowed, 'port' => 80], $others, $cfg, $allowList
    )));
});
check('rejects a path that is not a known worktree', function () use ($others, $outside, $cfg, $allowList) {
    assertContains('not a worktree of this repository', implode(' ', wm_validate(
        ['name' => 'Beta', 'path' => $outside, 'port' => 8082], $others, $cfg, $allowList
    )));
});
check('rejects traversal out of an allowed worktree', function () use ($others, $allowed, $cfg, $allowList) {
    assertContains('not a worktree of this repository', implode(' ', wm_validate(
        ['name' => 'Beta', 'path' => $allowed.'/../outside', 'port' => 8082], $others, $cfg, $allowList
    )));
});
check('rejects a nonexistent path', function () use ($others, $cfg, $allowList) {
    assertContains('does not exist', implode(' ', wm_validate(
        ['name' => 'Beta', 'path' => '/nope/nowhere', 'port' => 8082], $others, $cfg, $allowList
    )));
});
check('rejects an allowed worktree with no docroot', function () use ($others, $tmp, $cfg, $allowList) {
    assertContains('No public/ directory', implode(' ', wm_validate(
        ['name' => 'Beta', 'path' => $tmp.'/nodocroot', 'port' => 8082], $others, $cfg, $allowList
    )));
});
check('rejects a quote in the path', function () use ($others, $cfg, $allowList) {
    assertContains('cannot contain quotes', implode(' ', wm_validate(
        ['name' => 'Beta', 'path' => '/srv/"x', 'port' => 8082], $others, $cfg, $allowList
    )));
});
check('rejects a newline in the name', function () use ($others, $allowed, $cfg, $allowList) {
    assertContains('cannot contain quotes', implode(' ', wm_validate(
        ['name' => "Beta\nListen 22", 'path' => $allowed, 'port' => 8082], $others, $cfg, $allowList
    )));
});
check('rejects a blank name', function () use ($others, $allowed, $cfg, $allowList) {
    assertContains('Name is required', implode(' ', wm_validate(
        ['name' => '  ', 'path' => $allowed, 'port' => 8082], $others, $cfg, $allowList
    )));
});
check('rejects a name that slugs to nothing', function () use ($others, $allowed, $cfg, $allowList) {
    assertContains('at least one letter or digit', implode(' ', wm_validate(
        ['name' => '///', 'path' => $allowed, 'port' => 8082], $others, $cfg, $allowList
    )));
});
check('rejects a blank path', function () use ($others, $cfg, $allowList) {
    assertContains('Path is required', implode(' ', wm_validate(
        ['name' => 'Beta', 'path' => '', 'port' => 8082], $others, $cfg, $allowList
    )));
});
check('a stopped service still reserves its port', function () use ($allowed, $cfg, $allowList) {
    $stopped = [['id' => 'alpha', 'name' => 'Alpha', 'path' => '/srv/alpha', 'port' => 8081, 'enabled' => false]];
    assertContains('already used by "Alpha"', implode(' ', wm_validate(
        ['name' => 'Beta', 'path' => $allowed, 'port' => 8081], $stopped, $cfg, $allowList
    )));
});

array_map('rmdir', [$allowed.'/public', $outside.'/public', $allowed, $outside, $tmp.'/nodocroot']);
@rmdir($tmp);

group('wm_is_safe_branch');
check('accepts a normal branch', fn () => assertSame(true, wm_is_safe_branch('feature/checkout-redesign')));
check('accepts dots and underscores', fn () => assertSame(true, wm_is_safe_branch('release/v1.2_rc')));
check('rejects empty', fn () => assertSame(false, wm_is_safe_branch('')));
check('rejects a space', fn () => assertSame(false, wm_is_safe_branch('my branch')));
check('accepts characters git allows but a shell would eat', function () {
    foreach (['Changes-For-Ticket-(RACI)', 'RemoveDate&Kernel', 'a;b', 'a|b', 'a$b', 'a`b', 'a<b'] as $branch) {
        assertSame(true, wm_is_safe_branch($branch), $branch);
    }
});
check('rejects a single quote, the quoting character', fn () => assertSame(false, wm_is_safe_branch("a'b")));
check('rejects git-illegal characters', function () {
    foreach (['~', '^', ':', '?', '*', '[', '\\'] as $char) {
        assertSame(false, wm_is_safe_branch('a'.$char.'b'), "char $char");
    }
});
check('rejects a double dot', fn () => assertSame(false, wm_is_safe_branch('a..b')));
check('rejects a leading dash', fn () => assertSame(false, wm_is_safe_branch('-rf')));
check('rejects a trailing slash', fn () => assertSame(false, wm_is_safe_branch('feature/')));
check('rejects a .lock suffix', fn () => assertSame(false, wm_is_safe_branch('main.lock')));
check('rejects a newline', fn () => assertSame(false, wm_is_safe_branch("main\nrm -rf /")));

group('wm_is_safe_dirname');
check('accepts a plain name', fn () => assertSame(true, wm_is_safe_dirname('checkout-redesign')));
check('rejects a slash', fn () => assertSame(false, wm_is_safe_dirname('a/b')));
check('rejects traversal', fn () => assertSame(false, wm_is_safe_dirname('..')));
check('rejects empty', fn () => assertSame(false, wm_is_safe_dirname('')));

group('wm_worktree_command');
$mkCfg = testConfig(['repo_root' => '/srv/app', 'worktree_dir' => '.worktrees']);
check('creates a new branch by default', fn () => assertContains(
    'git worktree add .worktrees/feat feature/x',
    wm_worktree_command('feature/x', 'feat', false, [], $mkCfg)
));
check('passes -b when creating the branch', fn () => assertContains(
    'git worktree add .worktrees/feat -b feature/x',
    wm_worktree_command('feature/x', 'feat', true, [], $mkCfg)
));
check('starts by entering the repository', fn () => assertSame(
    0,
    strpos(wm_worktree_command('x', 'x', true, [], $mkCfg), 'cd /srv/app')
));
check('chains steps with &&', function () use ($mkCfg) {
    $cmd = wm_worktree_command('x', 'x', true, ['env' => true, 'composer' => true], $mkCfg);
    assertSame(3, substr_count($cmd, '&&'));
});
check('adds the .env copy', fn () => assertContains(
    'cp .env .worktrees/feat/.env',
    wm_worktree_command('x', 'feat', true, ['env' => true], $mkCfg)
));
check('creates the writable directories', function () use ($mkCfg) {
    $cmd = wm_worktree_command('x', 'feat', true, ['dirs' => true], $mkCfg);
    assertContains('(cd .worktrees/feat && mkdir -p bootstrap/cache', $cmd);
    assertContains('storage/framework/cache/data', $cmd);
    assertContains('chmod -R 777 bootstrap/cache', $cmd);
    // The subshell must close, or the rest of the chain runs in the worktree.
    assertSame(substr_count($cmd, '('), substr_count($cmd, ')'));
});
check('creates directories before composer runs', function () use ($mkCfg) {
    // composer's post-autoload-dump hook runs artisan, which needs bootstrap/cache.
    $cmd = wm_worktree_command('x', 'feat', true, ['dirs' => true, 'composer' => true], $mkCfg);
    assertSame(true, strpos($cmd, 'mkdir -p') < strpos($cmd, 'composer install'));
});
check('honours a custom writable_dirs list', function () {
    $cmd = wm_worktree_command('x', 'feat', true, ['dirs' => true], testConfig([
        'repo_root' => '/srv/app',
        'writable_dirs' => ['var/cache'],
        'writable_mode' => '775',
    ]));
    assertContains('(cd .worktrees/feat && mkdir -p var/cache', $cmd);
    assertContains('chmod -R 775 var/cache', $cmd);
    assertSame(false, str_contains($cmd, 'bootstrap'));
});
check('skips the step when writable_dirs is empty', function () {
    $cmd = wm_worktree_command('x', 'feat', true, ['dirs' => true], testConfig([
        'repo_root' => '/srv/app',
        'writable_dirs' => [],
    ]));
    assertSame(false, str_contains($cmd, 'mkdir'));
});
check('adds composer install', fn () => assertContains(
    'composer install --working-dir=.worktrees/feat',
    wm_worktree_command('x', 'feat', true, ['composer' => true], $mkCfg)
));
check('adds key:generate', fn () => assertContains(
    'php .worktrees/feat/artisan key:generate',
    wm_worktree_command('x', 'feat', true, ['key' => true], $mkCfg)
));
check('adds npm install and build', function () use ($mkCfg) {
    $cmd = wm_worktree_command('x', 'feat', true, ['npm' => true], $mkCfg);
    assertContains('npm --prefix .worktrees/feat install', $cmd);
    assertContains('npm --prefix .worktrees/feat run build', $cmd);
});
check('omits every unselected step', function () use ($mkCfg) {
    $cmd = wm_worktree_command('x', 'feat', true, [], $mkCfg);
    foreach (['cp .env', 'composer', 'npm', 'artisan', 'mkdir'] as $absent) {
        assertSame(false, str_contains($cmd, $absent), $absent);
    }
});
check('honours a custom worktree_dir', fn () => assertContains(
    'git worktree add trees/feat',
    wm_worktree_command('x', 'feat', false, [], testConfig(['repo_root' => '/srv/app', 'worktree_dir' => 'trees/']))
));

group('wm_resolve_branch_mode');
$localBranches = ['develop', 'feature/existing', 'feature/parked'];
$inWorktrees = ['develop'];
check('an unknown branch is created with -b', function () use ($localBranches, $inWorktrees) {
    $mode = wm_resolve_branch_mode('feature/brand-new', $localBranches, $inWorktrees);
    assertSame(false, $mode['exists']);
    assertSame(true, $mode['create']);
    assertSame(false, $mode['checked_out']);
});
check('an existing branch is checked out, not created', function () use ($localBranches, $inWorktrees) {
    $mode = wm_resolve_branch_mode('feature/existing', $localBranches, $inWorktrees);
    assertSame(true, $mode['exists']);
    assertSame(false, $mode['create'], 'must not pass -b for an existing branch');
});
check('a branch already in a worktree is flagged', function () use ($localBranches, $inWorktrees) {
    $mode = wm_resolve_branch_mode('develop', $localBranches, $inWorktrees);
    assertSame(true, $mode['checked_out']);
    assertSame(false, $mode['create']);
});
check('matching is exact, not a prefix', function () use ($localBranches, $inWorktrees) {
    assertSame(true, wm_resolve_branch_mode('feature/exist', $localBranches, $inWorktrees)['create']);
});
check('the resolved mode drives the command', function () use ($localBranches, $inWorktrees) {
    $cfg = testConfig(['repo_root' => '/srv/app']);
    $existing = wm_resolve_branch_mode('feature/existing', $localBranches, $inWorktrees);
    $fresh = wm_resolve_branch_mode('feature/new', $localBranches, $inWorktrees);

    assertContains(
        'git worktree add .worktrees/x feature/existing',
        wm_worktree_command('feature/existing', 'x', $existing['create'], [], $cfg)
    );
    assertContains(
        'git worktree add .worktrees/x -b feature/new',
        wm_worktree_command('feature/new', 'x', $fresh['create'], [], $cfg)
    );
});

group('wm_available_branches');
$branchList = "develop\nmain\nfeature/a\nfeature/b\n";
check('excludes branches already checked out', fn () => assertSame(
    ['feature/b', 'main'],
    wm_available_branches($branchList, ['develop', 'feature/a'])
));
check('sorts the result', fn () => assertSame(
    ['develop', 'feature/a', 'feature/b', 'main'],
    wm_available_branches($branchList, [])
));
check('drops names git itself would reject', fn () => assertSame(
    ['ok'],
    wm_available_branches("ok\nbad name\nbad~name\n", [])
));
check('keeps names needing shell quoting', fn () => assertSame(
    ['Ticket-(RACI)'],
    wm_available_branches("Ticket-(RACI)\n", [])
));

group('wm_shell_quote');
check('leaves a plain branch unquoted', fn () => assertSame('feature/x', wm_shell_quote('feature/x')));
check('quotes parentheses', fn () => assertSame("'Ticket-(RACI)'", wm_shell_quote('Ticket-(RACI)')));
check('quotes an ampersand', fn () => assertSame("'a&b'", wm_shell_quote('a&b')));
check('quotes a branch needing it inside the command', fn () => assertContains(
    "-b 'Changes-For-Ticket-(RACI)'",
    wm_worktree_command('Changes-For-Ticket-(RACI)', 'raci', true, [], testConfig(['repo_root' => '/srv/app']))
));
check('handles empty output', fn () => assertSame([], wm_available_branches('', [])));
check('deduplicates', fn () => assertSame(['a'], wm_available_branches("a\na\n", [])));

group('wm_detect_repo_root');
check('finds the repository containing this file', function () {
    $root = wm_detect_repo_root(__DIR__);
    assertSame(true, $root === null || is_dir($root.'/.git') || is_file($root.'/.git'));
});
check('returns null above the filesystem root', fn () => assertSame(null, wm_detect_repo_root('/')));
check('skips the tool\'s own repository and keeps walking up', function () {
    $base = sys_get_temp_dir().'/wm-repo-'.getmypid();
    @mkdir($base.'/outer/inner/.git', 0777, true);
    @mkdir($base.'/outer/.git', 0777, true);

    assertSame($base.'/outer', wm_detect_repo_root($base.'/outer/inner', $base.'/outer/inner'));
    assertSame($base.'/outer/inner', wm_detect_repo_root($base.'/outer/inner'));

    array_map('rmdir', [$base.'/outer/inner/.git', $base.'/outer/inner', $base.'/outer/.git', $base.'/outer', $base]);
});

group('wm_config');
check('resolves without a config.php', function () {
    $config = wm_config(sys_get_temp_dir());
    assertSame(true, isset($config['port_start'], $config['port_end'], $config['docroot_suffix']));
});
check('exposes app_dir and staged_conf', function () {
    $config = wm_config(sys_get_temp_dir());
    assertSame(sys_get_temp_dir(), $config['app_dir']);
    assertContains('generated/', $config['staged_conf']);
});
check('every documented key has a default', function () {
    foreach (['repo_root', 'apachectl', 'managed_conf', 'main_conf', 'backup_dir', 'helper_path',
        'port_start', 'port_end', 'docroot_suffix', 'server_name_pattern', 'bind', 'port', 'auth_token'] as $key) {
        assertSame(true, array_key_exists($key, wm_default_config()), $key);
    }
});

group('wm_config_problems');
check('flags a missing repository', function () {
    $problems = wm_config_problems(testConfig(['repo_root' => null, 'apachectl' => '/bin/sh', 'managed_conf' => '/tmp/x.conf']));
    assertContains('No git repository found', implode(' ', $problems));
});
check('flags an inverted port range', function () {
    $problems = wm_config_problems(testConfig(['port_start' => 9000, 'port_end' => 8000]));
    assertContains('port_start is greater than port_end', implode(' ', $problems));
});
check('flags a missing apachectl', function () {
    $problems = wm_config_problems(testConfig(['apachectl' => null]));
    assertContains('Apache not found', implode(' ', $problems));
});

group('wm_removal_blocker');
$removeRoot = sys_get_temp_dir().'/wm-remove-'.getmypid();
@mkdir($removeRoot.'/.worktrees/feature-a', 0777, true);
$removeTree = $removeRoot.'/.worktrees/feature-a';
check('allows a listed worktree with no service', fn () => assertSame(
    null,
    wm_removal_blocker($removeTree, [], [$removeTree], $removeRoot)
));
check('allows a worktree whose service is stopped', fn () => assertSame(
    null,
    wm_removal_blocker($removeTree.'/', [['name' => 'a', 'path' => $removeTree, 'enabled' => false]], [$removeTree], $removeRoot)
));
check('refuses a worktree whose service is running', function () use ($removeTree, $removeRoot) {
    $blocker = wm_removal_blocker($removeTree, [['name' => 'a', 'path' => $removeTree, 'enabled' => true]], [$removeTree], $removeRoot);
    assertContains('Stop it before removing', (string) $blocker);
});
check('treats a service without an enabled flag as running', function () use ($removeTree, $removeRoot) {
    assertContains('still running', (string) wm_removal_blocker($removeTree, [['name' => 'a', 'path' => $removeTree]], [$removeTree], $removeRoot));
});
check('refuses the main checkout even if listed', function () use ($removeRoot) {
    assertContains('main checkout', (string) wm_removal_blocker($removeRoot, [], [$removeRoot], $removeRoot));
});
check('refuses a path git does not report', function () use ($removeRoot) {
    assertContains('not a worktree', (string) wm_removal_blocker('/etc', [], [$removeRoot.'/.worktrees/feature-a'], $removeRoot));
});
check('refuses an empty or unsafe path', function () use ($removeRoot) {
    assertContains('not a valid', (string) wm_removal_blocker('', [], [], $removeRoot));
    assertContains('not a valid', (string) wm_removal_blocker("/tmp/x\ny", [], ["/tmp/x\ny"], $removeRoot));
});
check('refuses a stopped worktree Apache still serves until Apply', function () use ($removeTree, $removeRoot) {
    $services = [['name' => 'a', 'path' => $removeTree, 'enabled' => false]];
    assertContains('Apply changes', (string) wm_removal_blocker($removeTree, $services, [$removeTree], $removeRoot, [$removeTree.'/']));
});
check('refuses a worktree another request is already removing', function () use ($removeTree, $removeRoot) {
    assertContains('already being removed', (string) wm_removal_blocker($removeTree, [], [$removeTree], $removeRoot, [], [$removeTree]));
});
check('refuses a worktree that has another worktree inside it', function () use ($removeTree, $removeRoot) {
    assertContains('Remove that one first', (string) wm_removal_blocker($removeTree, [], [$removeTree, $removeTree.'/.claude/worktrees/agent'], $removeRoot));
});

group('wm_unremovable_dir');
check('allows a tree this user can delete', fn () => assertSame(null, wm_unremovable_dir($removeTree)));
check('finds a non-empty folder this user cannot write', function () use ($removeTree) {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        return; // root can delete anything, so nothing is unremovable
    }
    @mkdir($removeTree.'/storage/cache', 0777, true);
    touch($removeTree.'/storage/cache/item');
    chmod($removeTree.'/storage/cache', 0555);
    $found = wm_unremovable_dir($removeTree);
    chmod($removeTree.'/storage/cache', 0755);
    unlink($removeTree.'/storage/cache/item');
    rmdir($removeTree.'/storage/cache');
    rmdir($removeTree.'/storage');
    assertSame($removeTree.'/storage/cache', $found);
});
@rmdir($removeTree);
@rmdir($removeRoot.'/.worktrees');
@rmdir($removeRoot);

group('wm_helper_can_reclaim');
$helperFile = sys_get_temp_dir().'/wm-helper-'.getmypid();
check('recognises a helper built from the current template', function () use ($helperFile) {
    file_put_contents($helperFile, (string) file_get_contents(__DIR__.'/bin/worktree-apply.template'));
    chmod($helperFile, 0755);
    assertSame(true, wm_helper_can_reclaim($helperFile));
});
check('refuses a helper installed before reclaim existed', function () use ($helperFile) {
    file_put_contents($helperFile, "#!/bin/bash\ncp \"\$STAGED\" \"\$TARGET\"\n");
    chmod($helperFile, 0755);
    assertSame(false, wm_helper_can_reclaim($helperFile));
});
check('refuses a helper from the first reclaim version, which handed over every file', function () use ($helperFile) {
    file_put_contents($helperFile, "#!/bin/bash\ncase \"\${1:-}\" in\n    reclaim) reclaim \"\${2:-}\"; exit \$? ;;\nesac\n");
    chmod($helperFile, 0755);
    assertSame(false, wm_helper_can_reclaim($helperFile));
});
check('refuses a helper that is not installed', fn () => assertSame(false, wm_helper_can_reclaim($helperFile.'-missing')));
@unlink($helperFile);

/*
 * The root half of reclaim, run unprivileged: the template is rendered as
 * install.sh renders it, with chown swapped for echo, so each test sees what
 * root would hand over without anything changing owner. The test user plays
 * the web server's account and "nobody" the app's user.
 */
group('worktree-apply reclaim');
$reclaimRoot = (string) realpath(sys_get_temp_dir()).'/wm-reclaim-'.getmypid();
$reclaimGit = 'git -c user.email=t@t -c user.name=t -C '.escapeshellarg($reclaimRoot);
@mkdir($reclaimRoot);
shell_exec("$reclaimGit init -q -b main && $reclaimGit commit -q --allow-empty -m init");
foreach (['good', 'relative', 'locked'] as $branch) {
    shell_exec("$reclaimGit worktree add -q $reclaimRoot/.worktrees/$branch -b $branch 2>&1");
}
@mkdir("$reclaimRoot/.worktrees/good/storage/cache/ab", 0777, true);
file_put_contents("$reclaimRoot/.worktrees/good/storage/cache/ab/entry", 'x');
@mkdir("$reclaimRoot/outside");
symlink("$reclaimRoot/outside", "$reclaimRoot/.worktrees/good/storage/link");
// The layout git writes with worktree.useRelativePaths.
file_put_contents("$reclaimRoot/.worktrees/relative/.git", "gitdir: ../../.git/worktrees/relative\n");
file_put_contents("$reclaimRoot/.git/worktrees/relative/gitdir", "../../../.worktrees/relative/.git\n");
$me = (string) (posix_getpwuid(posix_geteuid())['name'] ?? '');
$reclaim = function (string $path, string $webUsers = '', string $sudoUser = 'nobody', string $sudoUid = '65534') use ($reclaimRoot, $me): string {
    $script = strtr((string) file_get_contents(__DIR__.'/bin/worktree-apply.template'), [
        '@@STAGED_CONF@@' => "$reclaimRoot/staged",
        '@@MANAGED_CONF@@' => "$reclaimRoot/managed",
        '@@BACKUP_DIR@@' => "$reclaimRoot/backups",
        '@@APACHECTL@@' => '/bin/false',
        '@@REPO_ROOT@@' => $reclaimRoot,
        '@@WORKTREE_ROOT@@' => "$reclaimRoot/.worktrees",
        '@@WEB_USERS@@' => $webUsers === '' ? $me : $webUsers,
        '-execdir chown ' => '-execdir echo chown ',
    ]);
    file_put_contents("$reclaimRoot/helper", $script);
    chmod("$reclaimRoot/helper", 0755);

    return (string) shell_exec(sprintf(
        'cd / && env -i SUDO_USER=%s SUDO_UID=%s %s reclaim %s 2>&1',
        escapeshellarg($sudoUser), escapeshellarg($sudoUid), escapeshellarg("$reclaimRoot/helper"), escapeshellarg($path)
    ));
};

check('hands over only the web user\'s folders, never files or what a symlink points at', function () use ($reclaim, $reclaimRoot, $me) {
    $output = $reclaim("$reclaimRoot/.worktrees/good");
    assertContains('RECLAIMED OK', $output);
    assertContains("chown -h --from=$me -- nobody ./storage", $output);
    assertContains("chown -h --from=$me -- nobody ./ab", $output);
    assertSame(false, str_contains($output, 'entry'), 'a file was handed over');
    assertSame(false, str_contains($output, './link') || str_contains($output, 'outside'), 'a symlink was followed');
});
check('accepts a worktree git registered with relative paths', function () use ($reclaim, $reclaimRoot) {
    assertContains('RECLAIMED OK', $reclaim("$reclaimRoot/.worktrees/relative"));
});
check('refuses paths that are not a worktree inside the worktree folder', function () use ($reclaim, $reclaimRoot) {
    @mkdir("$reclaimRoot/.worktrees/plain");
    @mkdir("$reclaimRoot/.worktrees/linked");
    @symlink("$reclaimRoot/.worktrees/good/.git", "$reclaimRoot/.worktrees/linked/.git");
    @mkdir("$reclaimRoot/.worktrees/stray");
    file_put_contents("$reclaimRoot/.worktrees/stray/.git", "gitdir: /etc\n");

    foreach ([
        '/etc' => 'is not inside',
        "$reclaimRoot" => 'is not inside',
        "$reclaimRoot/.worktrees" => 'is not inside',
        "$reclaimRoot/.worktrees/good/../.." => 'is not inside',
        "$reclaimRoot/.worktrees/missing" => 'not found',
        "$reclaimRoot/.worktrees/plain" => 'is not a git worktree',
        "$reclaimRoot/.worktrees/linked" => 'is not a git worktree',
        "$reclaimRoot/.worktrees/stray" => 'is not a worktree of',
    ] as $path => $error) {
        $output = $reclaim($path);
        assertContains($error, $output);
        assertSame(false, str_contains($output, 'chown') || str_contains($output, 'RECLAIMED'), "$path was reclaimed");
    }
});
check('refuses a caller that is not the app\'s user through sudo', function () use ($reclaim, $reclaimRoot) {
    assertContains('must be run through sudo', $reclaim("$reclaimRoot/.worktrees/good", '', 'root', '0'));
    assertContains('must be run through sudo', $reclaim("$reclaimRoot/.worktrees/good", '', '', ''));
});
check('refuses when the app\'s user is listed as a web user', function () use ($reclaim, $reclaimRoot) {
    assertContains('listed as a web server account', $reclaim("$reclaimRoot/.worktrees/good", 'www-data nobody'));
});

group('wm_git_remove_refusal');
check('lets a clean worktree go', fn () => assertSame(null, wm_git_remove_refusal($reclaimRoot, "$reclaimRoot/.worktrees/relative", false)));
check('refuses uncommitted files the way git does, unless forced', function () use ($reclaimRoot) {
    $refusal = (string) wm_git_remove_refusal($reclaimRoot, "$reclaimRoot/.worktrees/good", false);
    assertSame(true, wm_remove_needs_force($refusal), $refusal);
    assertSame(null, wm_git_remove_refusal($reclaimRoot, "$reclaimRoot/.worktrees/good", true));
});
check('refuses a locked worktree even when forced', function () use ($reclaimRoot, $reclaimGit) {
    shell_exec("$reclaimGit worktree lock $reclaimRoot/.worktrees/locked");
    $refusal = (string) wm_git_remove_refusal($reclaimRoot, "$reclaimRoot/.worktrees/locked", true);
    assertContains('locked', $refusal);
    assertSame(false, wm_remove_needs_force($refusal));
});
shell_exec('rm -rf '.escapeshellarg($reclaimRoot));

group('wm_path_served');
check('matches a DocumentRoot inside the worktree', fn () => assertSame(true, wm_path_served('/srv/wt/a', ['/srv/wt/a/public'])));
check('matches the worktree itself', fn () => assertSame(true, wm_path_served('/srv/wt/a/', ['/srv/wt/a'])));
check('ignores a parent DocumentRoot and a sibling with a shared prefix', fn () => assertSame(false, wm_path_served('/srv/wt/a', ['/srv', '/srv/wt/ab/public'])));

group('wm_conf_document_roots');
$confDir = sys_get_temp_dir().'/wm-conf-'.getmypid();
@mkdir($confDir.'/extra', 0777, true);
file_put_contents($confDir.'/httpd.conf', "ServerRoot \"$confDir\"\nDocumentRoot \"/srv/htdocs\"\n# DocumentRoot /srv/commented\nInclude extra/*.conf\nIncludeOptional extra/missing-*.conf\n");
file_put_contents($confDir.'/extra/vhosts.conf', "<VirtualHost *:8090>\n    DocumentRoot /srv/wt/demo/public/\n</VirtualHost>\nInclude $confDir/httpd.conf\n");
check('follows includes relative to ServerRoot, skipping comments and loops', fn () => assertSame(
    ['/srv/htdocs', '/srv/wt/demo/public'],
    wm_conf_document_roots($confDir.'/httpd.conf')
));
check('returns nothing for a missing file', fn () => assertSame([], wm_conf_document_roots($confDir.'/nope.conf')));
check('reads an included directory and its subdirectories', function () use ($confDir) {
    @mkdir($confDir.'/extra/sub', 0777, true);
    file_put_contents($confDir.'/extra/sub/hand.conf', "DocumentRoot /srv/wt/hand/public\n");
    file_put_contents($confDir.'/dir.conf', "Include $confDir/extra/\n");
    $roots = wm_conf_document_roots($confDir.'/dir.conf');
    unlink($confDir.'/dir.conf');
    unlink($confDir.'/extra/sub/hand.conf');
    rmdir($confDir.'/extra/sub');
    assertContains('/srv/wt/hand/public', implode(' ', $roots));
});
unlink($confDir.'/extra/vhosts.conf');
unlink($confDir.'/httpd.conf');
rmdir($confDir.'/extra');
rmdir($confDir);

group('wm_removal_allowed');
check('allows loopback without a token', function () {
    assertSame(true, wm_removal_allowed(null, '127.0.0.1'));
    assertSame(true, wm_removal_allowed('', '::1'));
    assertSame(true, wm_removal_allowed(null, '::ffff:127.0.0.1'));
});
check('refuses another machine without a token', fn () => assertSame(false, wm_removal_allowed(null, '10.100.20.8', ['10.100.20.57'])));
check('allows this machine over its own LAN address', function () {
    assertSame(true, wm_removal_allowed(null, '10.100.20.57', ['127.0.0.1', '10.100.20.57']));
    assertSame(true, wm_removal_allowed(null, '::ffff:10.100.20.57', ['10.100.20.57']));
});
check('refuses an empty client address', fn () => assertSame(false, wm_removal_allowed(null, '', [''])));
check('allows any machine once a token is set', fn () => assertSame(true, wm_removal_allowed('s3cret', '10.100.20.8')));

group('wm_host_allowed');
check('accepts IP addresses with or without a port', function () {
    assertSame(true, wm_host_allowed('10.100.20.57:9999', [], 'devbox'));
    assertSame(true, wm_host_allowed('[::1]:9999', [], 'devbox'));
    assertSame(true, wm_host_allowed('127.0.0.1', [], 'devbox'));
});
check('accepts localhost and the machine name', function () {
    assertSame(true, wm_host_allowed('localhost:9999', [], 'devbox'));
    assertSame(true, wm_host_allowed('DevBox:9999', [], 'devbox.corp.lan'));
    assertSame(true, wm_host_allowed('devbox.corp.lan:9999', [], 'devbox.corp.lan'));
});
check('accepts configured names', fn () => assertSame(true, wm_host_allowed('wm.team.lan:9999', ['wm.team.lan'], 'devbox')));
check('refuses any other name, as DNS rebinding sends', function () {
    assertSame(false, wm_host_allowed('evil.test:9999', [], 'devbox'));
    assertSame(false, wm_host_allowed('', [], 'devbox'));
    assertSame(false, wm_host_allowed('devbox.evil.test', [], 'devbox'));
});

group('wm_cross_site_blocker');
check('allows JSON from the same origin', fn () => assertSame(null, wm_cross_site_blocker('application/json', 'http://10.0.0.5:9999', '10.0.0.5:9999')));
check('allows JSON with no Origin header', fn () => assertSame(null, wm_cross_site_blocker('application/json; charset=utf-8', null, 'localhost:9999')));
check('refuses a simple form content type', function () {
    assertContains('application/json', (string) wm_cross_site_blocker('text/plain', null, 'localhost:9999'));
    assertContains('application/json', (string) wm_cross_site_blocker(null, null, 'localhost:9999'));
});
check('refuses another origin', fn () => assertContains('Cross-site', (string) wm_cross_site_blocker('application/json', 'http://evil.test', 'localhost:9999')));
check('refuses the same host on another port', fn () => assertContains('Cross-site', (string) wm_cross_site_blocker('application/json', 'http://localhost:8010', 'localhost:9999')));

group('wm_remove_needs_force');
check('detects the local-changes refusal', fn () => assertSame(
    true,
    wm_remove_needs_force("fatal: '/x' contains modified or untracked files, use --force to delete it")
));
check('does not offer force for a locked worktree', fn () => assertSame(
    false,
    wm_remove_needs_force("fatal: cannot remove a locked working tree, lock reason: wip\nuse 'remove -f -f' to override or unlock first")
));

group('wm_stage_config');
$stageDir = sys_get_temp_dir().'/wm-stage-'.getmypid();
check('writes the config, creating its folder', function () use ($stageDir) {
    assertSame(null, wm_stage_config($stageDir.'/generated/httpd-worktrees.conf', "Listen 8081\n"));
    assertSame("Listen 8081\n", file_get_contents($stageDir.'/generated/httpd-worktrees.conf'));
});
check('reports a folder it cannot write, leaving the old file in place', function () use ($stageDir) {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        return; // root can write anywhere
    }
    $file = $stageDir.'/generated/httpd-worktrees.conf';
    chmod($file, 0444);
    chmod(dirname($file), 0555);
    $error = wm_stage_config($file, "Listen 8082\n");
    chmod(dirname($file), 0755);
    chmod($file, 0644);
    assertContains('Could not write', (string) $error);
    assertSame("Listen 8081\n", file_get_contents($file));
});
@unlink($stageDir.'/generated/httpd-worktrees.conf');
@rmdir($stageDir.'/generated');
@rmdir($stageDir);

group('wm_removal_blocker — locks');
check('refuses a locked worktree, naming who locked it', function () use ($removeTree, $removeRoot) {
    @mkdir($removeTree, 0777, true);
    $blocker = (string) wm_removal_blocker($removeTree, [], [$removeTree], $removeRoot, [], [], [$removeTree => 'alice']);
    @rmdir($removeTree);
    assertContains('locked by alice', $blocker);
});

group('wm_parse_branch_refs');
check('reads date and a deleted upstream', function () {
    $refs = wm_parse_branch_refs("feature/a\t1700000000\t[gone]\nfix-b\t1700000100\t[ahead 2]\nlocal\t1700000200\t\n");
    assertSame(['date' => 1700000000, 'gone' => true], $refs['feature/a']);
    assertSame(false, $refs['fix-b']['gone']);
    assertSame(1700000200, $refs['local']['date']);
});
check('skips blank lines', fn () => assertSame([], wm_parse_branch_refs("\n\n")));

group('wm_cleanup_candidate');
$now = 1800000000;
$old = $now - 40 * 86400;
check('offers a merged, clean, idle worktree', fn () => assertSame(true, wm_cleanup_candidate(['merged' => true, 'dirty' => 0, 'last_commit' => $old], false, $now, 30)));
check('offers one whose remote branch is gone', fn () => assertSame(true, wm_cleanup_candidate(['gone' => true, 'dirty' => 0, 'last_commit' => $old], false, $now, 30)));
check('keeps unmerged work', fn () => assertSame(false, wm_cleanup_candidate(['merged' => false, 'gone' => false, 'dirty' => 0, 'last_commit' => $old], false, $now, 30)));
check('keeps uncommitted changes', fn () => assertSame(false, wm_cleanup_candidate(['merged' => true, 'dirty' => 3, 'last_commit' => $old], false, $now, 30)));
check('keeps a worktree whose status could not be read', fn () => assertSame(false, wm_cleanup_candidate(['merged' => true, 'dirty' => null, 'last_commit' => $old], false, $now, 30)));
check('keeps recent work', fn () => assertSame(false, wm_cleanup_candidate(['merged' => true, 'dirty' => 0, 'last_commit' => $now - 86400], false, $now, 30)));
check('keeps a locked worktree', fn () => assertSame(false, wm_cleanup_candidate(['merged' => true, 'dirty' => 0, 'last_commit' => $old], true, $now, 30)));

group('wm_health_state');
check('a stopped service is stopped whatever answers', fn () => assertSame('stopped', wm_health_state(false, true, 200)));
check('a port not yet applied is pending, not down', fn () => assertSame('pending', wm_health_state(true, false, null)));
check('no answer is down', fn () => assertSame('down', wm_health_state(true, true, null)));
check('a server error is an error', fn () => assertSame('error', wm_health_state(true, true, 500)));
check('a redirect or a 404 still means the app is up', function () {
    assertSame('ok', wm_health_state(true, true, 302));
    assertSame('ok', wm_health_state(true, true, 404));
});

group('wm_probe_result');
check('reads the HTTP status of a finished request', fn () => assertSame(['state' => 'error', 'detail' => null], wm_probe_result(CURLE_OK, 500, 10)));
check('calls a timeout slow, not down', fn () => assertSame(['state' => 'error', 'detail' => 'No answer within 10 seconds.'], wm_probe_result(CURLE_OPERATION_TIMEDOUT, 0, 10)));
check('calls a refused connection down', fn () => assertSame('down', wm_probe_result(CURLE_COULDNT_CONNECT, 0, 10)['state']));

group('logs');
$logDir = sys_get_temp_dir().'/wm-logs-'.getmypid();
@mkdir($logDir.'/wt/storage/logs', 0777, true);
check('tails the last lines of a file', function () use ($logDir) {
    file_put_contents($logDir.'/a.log', "one\ntwo\nthree\n");
    assertSame("two\nthree", wm_tail_file($logDir.'/a.log', 2));
});
check('drops the partial first line when reading from the middle', function () use ($logDir) {
    file_put_contents($logDir.'/b.log', "aaaaaaaaaa\nbbb\nccc\n");
    assertSame("bbb\nccc", wm_tail_file($logDir.'/b.log', 10, 9));
});
check('returns null for a missing file', fn () => assertSame(null, wm_tail_file($logDir.'/missing.log', 10)));
check('finds the newest Laravel log', function () use ($logDir) {
    file_put_contents($logDir.'/wt/storage/logs/laravel-2026-01-01.log', 'old');
    touch($logDir.'/wt/storage/logs/laravel-2026-01-01.log', time() - 100);
    file_put_contents($logDir.'/wt/storage/logs/laravel.log', 'new');
    assertSame(realpath($logDir.'/wt/storage/logs/laravel.log'), wm_newest_laravel_log($logDir.'/wt'));
});
check('ignores a log symlinked out of the worktree', function () use ($logDir) {
    unlink($logDir.'/wt/storage/logs/laravel.log');
    unlink($logDir.'/wt/storage/logs/laravel-2026-01-01.log');
    symlink($logDir.'/a.log', $logDir.'/wt/storage/logs/laravel.log');
    $found = wm_newest_laravel_log($logDir.'/wt');
    unlink($logDir.'/wt/storage/logs/laravel.log');
    assertSame(null, $found);
});
check('puts the Apache error log under ServerRoot/logs', function () use ($logDir) {
    file_put_contents($logDir.'/httpd.conf', "ServerRoot \"/opt/lampp\"\nListen 80\n");
    assertSame('/opt/lampp/logs/worktree-my-wt-error_log', wm_apache_error_log('my-wt', testConfig(['main_conf' => $logDir.'/httpd.conf'])));
});
check('prefers a configured log_dir', fn () => assertSame('/var/log/x/worktree-a-error_log', wm_apache_error_log('a', testConfig(['log_dir' => '/var/log/x/']))));
foreach (['a.log', 'b.log', 'httpd.conf'] as $file) {
    @unlink($logDir.'/'.$file);
}
@rmdir($logDir.'/wt/storage/logs');
@rmdir($logDir.'/wt/storage');
@rmdir($logDir.'/wt');
@rmdir($logDir);

group('wm_available_actions');
check('offers only the actions whose file the worktree has', function () {
    $dir = sys_get_temp_dir().'/wm-actions-'.getmypid();
    @mkdir($dir);
    touch($dir.'/artisan');
    touch($dir.'/composer.json');
    $actions = wm_available_actions($dir);
    unlink($dir.'/artisan');
    unlink($dir.'/composer.json');
    rmdir($dir);
    assertSame(['clear', 'autoload', 'composer'], $actions);
});
check('never builds a command from the request', function () {
    foreach (wm_maintenance_actions() as $action) {
        assertSame(true, is_array($action['argv']) && $action['argv'] !== []);
    }
});

group('wm_validate_meta');
check('accepts owner, note, link and lock', function () {
    [$meta, $errors] = wm_validate_meta(['owner' => ' alice ', 'note' => "line one\r\nline two", 'link' => 'https://github.com/x/y/pull/1', 'locked' => true]);
    assertSame([], $errors);
    assertSame(['owner' => 'alice', 'note' => "line one\nline two", 'link' => 'https://github.com/x/y/pull/1', 'locked' => true], $meta);
});
check('refuses a link that is not http', fn () => assertSame(1, count(wm_validate_meta(['link' => 'javascript:alert(1)'])[1])));
check('refuses control characters in the owner', fn () => assertSame(1, count(wm_validate_meta(['owner' => "a\nb"])[1])));
check('refuses a note that is too long', fn () => assertSame(1, count(wm_validate_meta(['note' => str_repeat('x', 1001)])[1])));
check('treats only true as locked', fn () => assertSame(false, wm_validate_meta(['locked' => 'yes'])[0]['locked']));
check('knows empty metadata', function () {
    assertSame(true, wm_meta_is_empty(wm_validate_meta([])[0]));
    assertSame(false, wm_meta_is_empty(wm_validate_meta(['locked' => true])[0]));
});

group('wm_create_command');
check('passes folder and branch as separate arguments', fn () => assertSame(
    ['/s.sh', 'my-wt', '--branch', 'feature/x', '--npm'],
    wm_create_command('/s.sh', 'my-wt', 'feature/x', true)
));
check('omits npm unless asked', fn () => assertSame(['/s.sh', 'a', '--branch', 'a'], wm_create_command('/s.sh', 'a', 'a', false)));

group('wm_read_env_value');
check('reads quoted and unquoted values', function () {
    $file = sys_get_temp_dir().'/wm-env-'.getmypid();
    file_put_contents($file, "WT_BASE=origin/develop\nWT_COPY=\".env storage/installed\"\n");
    $base = wm_read_env_value($file, 'WT_BASE');
    $copy = wm_read_env_value($file, 'WT_COPY');
    $missing = wm_read_env_value($file, 'NOPE');
    unlink($file);
    assertSame('origin/develop', $base);
    assertSame('.env storage/installed', $copy);
    assertSame(null, $missing);
});

group('wm_job_path');
check('adds the newest nvm node when npm is missing', function () {
    $home = sys_get_temp_dir().'/wm-home-'.getmypid();
    foreach (['v9.11.0', 'v22.1.0', 'v18.0.0'] as $version) {
        @mkdir("$home/.nvm/versions/node/$version/bin", 0777, true);
    }
    $path = wm_job_path(testConfig(['extra_path' => ['/opt/x/']]), '/wm-none/a:/wm-none/b', $home);
    foreach (['v9.11.0', 'v22.1.0', 'v18.0.0'] as $version) {
        rmdir("$home/.nvm/versions/node/$version/bin");
        rmdir("$home/.nvm/versions/node/$version");
    }
    rmdir("$home/.nvm/versions/node");
    rmdir("$home/.nvm/versions");
    rmdir("$home/.nvm");
    rmdir($home);
    assertSame("/wm-none/a:/wm-none/b:/opt/x:$home/.nvm/versions/node/v22.1.0/bin", $path);
});

group('jobs');
$jobDir = sys_get_temp_dir().'/wm-jobs-'.getmypid();
@mkdir($jobDir);
check('accepts only ids it hands out', function () {
    assertSame(true, wm_is_job_id('0123456789abcdef'));
    assertSame(false, wm_is_job_id('../../etc/passwd'));
});
check('writes and reads a job', function () use ($jobDir) {
    wm_job_write($jobDir, ['id' => 'aaaaaaaaaaaaaaaa', 'label' => 'x']);
    assertSame('x', wm_job_read($jobDir, 'aaaaaaaaaaaaaaaa')['label']);
    assertSame(null, wm_job_read($jobDir, 'bbbbbbbbbbbbbbbb'));
});
check('a finished job is not running', fn () => assertSame(false, wm_job_running(['finished_at' => 1, 'pid' => getmypid()], time())));
check('a job whose runner is alive is running', fn () => assertSame(true, wm_job_running(['finished_at' => null, 'pid' => getmypid()], time())));
check('a just-launched job without a pid is running, a stale one is not', function () {
    assertSame(true, wm_job_running(['created_at' => time()], time()));
    assertSame(false, wm_job_running(['created_at' => time() - 60], time()));
});
@unlink($jobDir.'/aaaaaaaaaaaaaaaa.json');
@rmdir($jobDir);

group('wm_collect_insights');
check('reports merged, dirty and size for real worktrees', function () {
    $repo = sys_get_temp_dir().'/wm-insights-'.getmypid();
    $git = 'git -c user.email=t@t -c user.name=t -C '.escapeshellarg($repo);
    @mkdir($repo);
    shell_exec("$git init -q -b main && $git commit -q --allow-empty -m init");
    shell_exec("$git worktree add -q $repo/wt-merged -b merged 2>&1");
    shell_exec("$git worktree add -q $repo/wt-ahead -b ahead 2>&1");
    shell_exec('git -c user.email=t@t -c user.name=t -C '.escapeshellarg("$repo/wt-ahead").' commit -q --allow-empty -m work');
    file_put_contents("$repo/wt-ahead/new.txt", 'x');

    $insights = wm_collect_insights($repo, 'main', [
        ['path' => "$repo/wt-merged", 'branch' => 'merged'],
        ['path' => "$repo/wt-ahead", 'branch' => 'ahead'],
    ]);
    shell_exec('rm -rf '.escapeshellarg($repo));

    assertSame(true, $insights["$repo/wt-merged"]['merged']);
    assertSame(0, $insights["$repo/wt-merged"]['dirty']);
    assertSame(false, $insights["$repo/wt-ahead"]['merged']);
    assertSame(1, $insights["$repo/wt-ahead"]['dirty']);
    assertSame(true, is_int($insights["$repo/wt-ahead"]['size_kib']) && is_int($insights["$repo/wt-ahead"]['last_commit']));
});

group('wm_format_kib');
check('keeps small sizes in KB', fn () => assertSame('512 KB', wm_format_kib(512)));
check('scales to MB', fn () => assertSame('1.5 MB', wm_format_kib(1536)));
check('scales to GB', fn () => assertSame('2.0 GB', wm_format_kib(2 * 1024 * 1024)));

// ---------------------------------------------------------------------------

echo "\n";
echo $failed === 0
    ? "All $passed assertions passed.\n"
    : "$passed passed, $failed FAILED.\n";

exit($failed === 0 ? 0 : 1);

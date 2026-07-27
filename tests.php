<?php

declare(strict_types=1);

/**
 * Assertions over lib.php. Run: php tests.php
 *
 * This tool lives outside the Laravel app, so it does not use the project's
 * Pest suite.
 */

require __DIR__.'/lib.php';

$passed = 0;
$failed = 0;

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
            "%sexpected %s, got %s",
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

echo "wm_slug\n";
check('lowercases and hyphenates', fn () => assertSame('kfc-contract-and-shift', wm_slug('KFC-Contract-and-shift')));
check('collapses runs of separators', fn () => assertSame('a-b', wm_slug('a___///b')));
check('trims leading and trailing hyphens', fn () => assertSame('feature-x', wm_slug('--feature/x--')));
check('returns empty for symbol-only input', fn () => assertSame('', wm_slug('///')));

echo "\nwm_parse_worktrees\n";
$porcelain = <<<'TXT'
worktree /opt/lampp/htdocs/enginepro
HEAD 65854faf
branch refs/heads/develop

worktree /opt/lampp/htdocs/enginepro/.worktrees/AI-Assistent
HEAD 48a1ff9e
branch refs/heads/AI-Assistent

worktree /opt/lampp/htdocs/enginepro/.worktrees/loose
HEAD abc1234
detached

TXT;
$parsed = wm_parse_worktrees($porcelain);
check('finds every worktree', fn () => assertSame(3, count($parsed)));
check('strips refs/heads/ from branch', fn () => assertSame('develop', $parsed[0]['branch']));
check('derives name from path', fn () => assertSame('AI-Assistent', $parsed[1]['name']));
check('marks detached heads', fn () => assertSame('(detached)', $parsed[2]['branch']));
check('handles empty input', fn () => assertSame([], wm_parse_worktrees('')));
check('handles missing trailing blank line', function () {
    $result = wm_parse_worktrees("worktree /a\nbranch refs/heads/main");
    assertSame(1, count($result));
    assertSame('main', $result[0]['branch']);
});

echo "\nwm_generate_config\n";
$services = [
    ['id' => 'beta', 'name' => 'Beta', 'path' => '/srv/beta', 'port' => 8090],
    ['id' => 'alpha', 'name' => 'Alpha', 'path' => '/srv/alpha/', 'port' => 8081],
];
$config = wm_generate_config($services);
check('emits a Listen line per service', function () use ($config) {
    assertContains("Listen 8081\n", $config);
    assertContains("Listen 8090\n", $config);
});
check('puts all Listen lines before the first VirtualHost', function () use ($config) {
    $lastListen = strrpos($config, 'Listen ');
    $firstVhost = strpos($config, '<VirtualHost');
    assertSame(true, $lastListen < $firstVhost);
});
check('appends /public to DocumentRoot', fn () => assertContains('DocumentRoot "/srv/alpha/public"', $config));
check('does not double the slash on trailing-slash paths', function () use ($config) {
    assertSame(false, str_contains($config, '//public'));
});
check('derives ServerName from id', fn () => assertContains('ServerName worktree-alpha.local', $config));
check('derives log names from id', fn () => assertContains('logs/worktree-beta-error_log', $config));
check('sorts services by port', function () use ($config) {
    assertSame(true, strpos($config, '<VirtualHost *:8081>') < strpos($config, '<VirtualHost *:8090>'));
});
check('produces balanced VirtualHost blocks', function () use ($config) {
    assertSame(substr_count($config, '<VirtualHost'), substr_count($config, '</VirtualHost>'));
});
check('handles an empty service list without emitting Listen', function () {
    $empty = wm_generate_config([]);
    assertSame(0, preg_match('/^Listen \d+/m', $empty));
    assertContains('No running worktree services', $empty);
});

echo "\nwm_generate_config — stopped services\n";
$mixed = [
    ['id' => 'up', 'name' => 'Up', 'path' => '/srv/up', 'port' => 8081, 'enabled' => true],
    ['id' => 'down', 'name' => 'Down', 'path' => '/srv/down', 'port' => 8082, 'enabled' => false],
];
$mixedConfig = wm_generate_config($mixed);
check('omits the Listen line for a stopped service', function () use ($mixedConfig) {
    assertContains("Listen 8081\n", $mixedConfig);
    assertSame(0, preg_match('/^Listen 8082/m', $mixedConfig));
});
check('omits the VirtualHost for a stopped service', function () use ($mixedConfig) {
    assertContains('<VirtualHost *:8081>', $mixedConfig);
    assertSame(false, str_contains($mixedConfig, '<VirtualHost *:8082>'));
});
check('records the stopped service as a comment', fn () => assertContains(
    '# Down is stopped (port 8082 reserved, not bound).',
    $mixedConfig
));
check('treats a missing enabled key as running', function () {
    $legacy = wm_generate_config([['id' => 'a', 'name' => 'A', 'path' => '/srv/a', 'port' => 8081]]);
    assertContains("Listen 8081\n", $legacy);
});
check('emits no Listen when every service is stopped', function () {
    $allDown = wm_generate_config([
        ['id' => 'a', 'name' => 'A', 'path' => '/srv/a', 'port' => 8081, 'enabled' => false],
    ]);
    assertSame(0, preg_match('/^Listen \d+/m', $allDown));
    assertContains('No running worktree services', $allDown);
});

echo "\nwm_import_config\n";
$existing = <<<'CONF'
# Worktree preview VirtualHosts
<VirtualHost *:8082>
    DocumentRoot "/opt/lampp/htdocs/enginepro/.worktrees/AI-Assistent/public"
    ServerName worktree-ai-assistent.local
</VirtualHost>

<VirtualHost *:8083>
    DocumentRoot "/opt/lampp/htdocs/enginepro/.worktrees/KFC-Contract-and-shift/public"
</VirtualHost>
CONF;
$imported = wm_import_config($existing);
check('imports every vhost', fn () => assertSame(2, count($imported)));
check('reads the port', fn () => assertSame(8082, $imported[0]['port']));
check('strips /public back to the worktree root', fn () => assertSame(
    '/opt/lampp/htdocs/enginepro/.worktrees/AI-Assistent',
    $imported[0]['path']
));
check('slugs the id from the directory name', fn () => assertSame('kfc-contract-and-shift', $imported[1]['id']));
check('returns empty for a config with no vhosts', fn () => assertSame([], wm_import_config('# nothing here')));
check('round-trips through generate', function () use ($imported) {
    assertSame($imported, wm_import_config(wm_generate_config($imported)));
});

echo "\nwm_next_free_port\n";
check('returns the range start when nothing is taken', fn () => assertSame(8081, wm_next_free_port([])));
check('skips taken ports', fn () => assertSame(8083, wm_next_free_port([
    ['port' => 8081], ['port' => 8082],
])));
check('fills a gap rather than appending', fn () => assertSame(8082, wm_next_free_port([
    ['port' => 8081], ['port' => 8083],
])));

echo "\nwm_rewrite_app_url\n";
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

echo "\nwm_config_has_listen\n";
$liveConf = "# header\nListen 8081\nListen 8083\n\n<VirtualHost *:8081>\n</VirtualHost>\n";
check('finds a bound port', fn () => assertSame(true, wm_config_has_listen($liveConf, 8081)));
check('does not find an unbound port', fn () => assertSame(false, wm_config_has_listen($liveConf, 8082)));
check('does not match a port as a prefix', fn () => assertSame(false, wm_config_has_listen("Listen 80811\n", 8081)));
check('does not match a Listen inside a comment', fn () => assertSame(false, wm_config_has_listen("# Listen 8090\n", 8090)));
check('tolerates leading whitespace', fn () => assertSame(true, wm_config_has_listen("   Listen 8090\n", 8090)));
check('returns false for an empty config', fn () => assertSame(false, wm_config_has_listen('', 8081)));

echo "\nwm_validate\n";
$others = [['id' => 'alpha', 'name' => 'Alpha', 'path' => '/srv/alpha', 'port' => 8081]];
$goodPath = sys_get_temp_dir().'/wm-test-'.getmypid();
@mkdir($goodPath.'/public', 0777, true);

check('accepts a valid service', fn () => assertSame([], wm_validate(
    ['name' => 'Beta', 'path' => $goodPath, 'port' => 8082],
    $others
)));
check('rejects a duplicate port', function () use ($others, $goodPath) {
    $errors = wm_validate(['name' => 'Beta', 'path' => $goodPath, 'port' => 8081], $others);
    assertSame(1, count($errors));
    assertContains('already used by "Alpha"', $errors[0]);
});
check('rejects a duplicate name', function () use ($others, $goodPath) {
    $errors = wm_validate(['name' => 'alpha', 'path' => $goodPath, 'port' => 8082], $others);
    assertContains('already exists', implode(' ', $errors));
});
check('rejects a port outside the range', function () use ($others, $goodPath) {
    assertContains('Port must be between', implode(' ', wm_validate(
        ['name' => 'Beta', 'path' => $goodPath, 'port' => 80], $others
    )));
});
check('rejects a missing path', function () use ($others) {
    assertContains('does not exist', implode(' ', wm_validate(
        ['name' => 'Beta', 'path' => '/nope/nowhere', 'port' => 8082], $others
    )));
});
check('rejects a directory with no public/', function () use ($others) {
    assertContains('No public/ directory', implode(' ', wm_validate(
        ['name' => 'Beta', 'path' => sys_get_temp_dir(), 'port' => 8082], $others
    )));
});
check('rejects a blank name', function () use ($others, $goodPath) {
    assertContains('Name is required', implode(' ', wm_validate(
        ['name' => '  ', 'path' => $goodPath, 'port' => 8082], $others
    )));
});
check('rejects a name that slugs to nothing', function () use ($others, $goodPath) {
    assertContains('at least one letter or digit', implode(' ', wm_validate(
        ['name' => '///', 'path' => $goodPath, 'port' => 8082], $others
    )));
});
check('a stopped service still reserves its port', function () use ($goodPath) {
    $stopped = [['id' => 'alpha', 'name' => 'Alpha', 'path' => '/srv/alpha', 'port' => 8081, 'enabled' => false]];
    assertContains('already used by "Alpha"', implode(' ', wm_validate(
        ['name' => 'Beta', 'path' => $goodPath, 'port' => 8081], $stopped
    )));
});

@rmdir($goodPath.'/public');
@rmdir($goodPath);

echo "\n";
echo $failed === 0
    ? "All $passed assertions passed.\n"
    : "$passed passed, $failed FAILED.\n";

exit($failed === 0 ? 0 : 1);

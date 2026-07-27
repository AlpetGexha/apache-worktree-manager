<?php

declare(strict_types=1);

/**
 * Show the resolved configuration and check the environment.
 *
 *     php bin/doctor.php
 *
 * Exits non-zero when something would stop the tool from working, so it is safe
 * to use as a setup check in a script.
 */

require dirname(__DIR__).'/lib.php';

$appDir = dirname(__DIR__);
$config = wm_config($appDir);

$hide = ['auth_token'];

echo "Resolved configuration\n";
echo str_repeat('-', 62), "\n";

foreach ($config as $key => $value) {
    if (is_array($value)) {
        continue;
    }

    $shown = match (true) {
        in_array($key, $hide, true) && $value !== null => '(set)',
        $value === null => '(not set)',
        is_bool($value) => $value ? 'true' : 'false',
        default => (string) $value,
    };

    printf("  %-22s %s\n", $key, $shown);
}

echo "\nSource\n";
echo str_repeat('-', 62), "\n";
printf("  %-22s %s\n", 'config.php', is_file($appDir.'/config.php') ? 'present' : 'absent (using detection)');

$envKeys = [];
foreach (array_keys(wm_default_config()) as $key) {
    if (getenv('WM_'.strtoupper($key)) !== false) {
        $envKeys[] = 'WM_'.strtoupper($key);
    }
}
printf("  %-22s %s\n", 'environment', $envKeys === [] ? 'none set' : implode(', ', $envKeys));

echo "\nChecks\n";
echo str_repeat('-', 62), "\n";

$checks = [
    'PHP 8.1 or newer' => PHP_VERSION_ID >= 80100,
    'git on PATH' => trim((string) @shell_exec('command -v git 2>/dev/null')) !== '',
    'apachectl executable' => $config['apachectl'] !== null && is_executable((string) $config['apachectl']),
    'managed config directory exists' => $config['managed_conf'] !== null && is_dir(dirname((string) $config['managed_conf'])),
    'repo_root is a git repository' => $config['repo_root'] !== null
        && (is_dir($config['repo_root'].'/.git') || is_file($config['repo_root'].'/.git')),
    'helper installed' => is_executable((string) $config['helper_path']),
    'generated/ is writable' => is_dir($appDir.'/generated')
        ? is_writable($appDir.'/generated')
        : is_writable($appDir),
];

foreach ($checks as $label => $ok) {
    printf("  [%s] %s\n", $ok ? ' ok ' : 'FAIL', $label);
}

$worktrees = [];
if ($config['repo_root'] !== null) {
    $porcelain = (string) @shell_exec(
        'git -C '.escapeshellarg((string) $config['repo_root']).' worktree list --porcelain 2>/dev/null'
    );
    $worktrees = wm_parse_worktrees($porcelain);
}

echo "\nWorktrees git reports (", count($worktrees), ")\n";
echo str_repeat('-', 62), "\n";
foreach ($worktrees as $worktree) {
    printf("  %-14s %s\n", $worktree['branch'] ?: '(none)', $worktree['path']);
}
if ($worktrees === []) {
    echo "  none\n";
}

$problems = wm_config_problems($config);

if ($problems !== []) {
    echo "\nProblems\n";
    echo str_repeat('-', 62), "\n";
    foreach ($problems as $problem) {
        echo "  - $problem\n";
    }
    echo "\nFix these in config.php (copy config.example.php to start).\n";
    exit(1);
}

if (! is_executable((string) $config['helper_path'])) {
    echo "\nEverything resolves, but the helper is not installed yet. Run:\n";
    echo "  sudo $appDir/install.sh\n";
    exit(1);
}

echo "\nAll good.\n";
exit(0);

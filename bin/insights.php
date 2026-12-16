<?php

declare(strict_types=1);

/**
 * Refresh the cleanup insights cache in the background.
 *
 *     php bin/insights.php
 *
 * server.php starts this detached when var/insights.json is missing or old.
 * git status and du visit every file in every worktree, which takes minutes
 * on a large repository, so the page reads the cache rather than waiting.
 * A second run while one is going exits at once.
 */

require dirname(__DIR__).'/lib.php';

$config = wm_config(dirname(__DIR__));

if ($config['repo_root'] === null) {
    exit(0);
}

$var = wm_var_dir($config);
@mkdir($var, 0775, true);

$lock = fopen($var.'/insights.lock', 'c');
if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$all = wm_parse_worktrees((string) shell_exec(
    'git -C '.escapeshellarg((string) $config['repo_root']).' worktree list --porcelain 2>/dev/null'
));

$mainPath = realpath((string) $config['repo_root']);
$base = (string) ($config['base_branch'] ?? '');
$worktrees = [];

foreach ($all as $worktree) {
    if (realpath($worktree['path']) === $mainPath) {
        $base = $base !== '' ? $base : $worktree['branch'];

        continue;
    }

    if (! $worktree['prunable'] && is_dir($worktree['path'])) {
        $worktrees[] = $worktree;
    }
}

$base = $base !== '' && $base !== '(detached)' ? $base : 'HEAD';

$cache = [
    'generated_at' => time(),
    'base' => $base,
    'worktrees' => wm_collect_insights((string) $config['repo_root'], $base, $worktrees),
];

$temp = $var.'/insights.json.'.getmypid().'.tmp';
file_put_contents($temp, (string) json_encode($cache, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
rename($temp, $var.'/insights.json');

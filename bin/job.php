<?php

declare(strict_types=1);

/**
 * Run one maintenance or create job in the background.
 *
 *     php bin/job.php <id>
 *
 * server.php starts this detached. It reads var/jobs/<id>.json, runs the job's
 * arguments directly (never through a shell) under `timeout`, sends all output
 * to var/jobs/<id>.log, and records the exit code when the job ends.
 */

require dirname(__DIR__).'/lib.php';

$config = wm_config(dirname(__DIR__));
$dir = wm_job_dir($config);
$id = (string) ($argv[1] ?? '');
$job = wm_job_read($dir, $id);

if ($job === null) {
    fwrite(STDERR, "No such job: $id\n");
    exit(1);
}

$job['pid'] = getmypid();
$job['started_at'] = time();
wm_job_write($dir, $job);

$log = $dir.'/'.$id.'.log';
$timeout = max(1, (int) $config['job_timeout']);

$process = proc_open(
    ['timeout', '--kill-after=10', (string) $timeout, ...$job['argv']],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
    $pipes,
    (string) $job['cwd'],
    array_merge(getenv(), (array) $job['env'])
);

$exitCode = $process === false ? 127 : proc_close($process);

if ($exitCode === 124) {
    file_put_contents($log, sprintf("\nStopped after %d seconds (job_timeout).\n", $timeout), FILE_APPEND);
}

$job = wm_job_read($dir, $id) ?? $job;
$job['exit_code'] = $exitCode;
$job['finished_at'] = time();
wm_job_write($dir, $job);

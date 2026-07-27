<?php

declare(strict_types=1);

/**
 * Print the resolved configuration as shell assignments, for install.sh and
 * uninstall.sh to source. Values are escaped, so paths with spaces survive.
 *
 *     eval "$(php bin/dump-config.php)"
 *     echo "$WM_APACHECTL"
 */

require dirname(__DIR__).'/lib.php';

$config = wm_config(dirname(__DIR__));

foreach ($config as $key => $value) {
    if ($value === null || is_array($value)) {
        continue;
    }

    printf("WM_%s=%s\n", strtoupper((string) $key), escapeshellarg((string) $value));
}

$problems = wm_config_problems($config);
printf("WM_PROBLEMS=%s\n", escapeshellarg(implode('; ', $problems)));

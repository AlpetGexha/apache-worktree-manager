<?php

declare(strict_types=1);

/**
 * Local configuration overrides.
 *
 * Copy to config.php and change only the keys you need — anything you leave out
 * is auto-detected. config.php is gitignored, so your machine's paths never end
 * up in the repository.
 *
 *     cp config.example.php config.php
 *
 * Every key can also be set as an environment variable using the WM_ prefix,
 * e.g. WM_PORT_START=9000. Precedence, lowest to highest:
 *
 *     built-in defaults  ->  auto-detection  ->  config.php  ->  environment
 *
 * Run `php bin/doctor.php` to see what the resolved configuration looks like.
 */

return [

    /*
     * The git repository whose worktrees are managed. Defaults to the first
     * repository found by walking up from this directory, so the usual case of
     * dropping the tool inside your project needs no setting at all.
     */
    // 'repo_root' => '/var/www/my-project',

    /*
     * Apache. All four are detected together by probing the well-known layouts
     * for XAMPP, Debian/Ubuntu, RHEL/Fedora and a source build. Set them only
     * if your Apache lives somewhere unusual.
     *
     * managed_conf is the file this tool owns and rewrites in full. Never point
     * it at a config you maintain by hand.
     */
    // 'apachectl'    => '/usr/sbin/apache2ctl',
    // 'managed_conf' => '/etc/apache2/conf-enabled/httpd-worktrees.conf',
    // 'main_conf'    => '/etc/apache2/apache2.conf',
    // 'backup_dir'   => '/var/backups/worktree-manager',

    /*
     * Port range offered to new services. Every port in it appears on the rail.
     */
    // 'port_start' => 8081,
    // 'port_end'   => 8199,

    /*
     * Subdirectory of a worktree that Apache serves. 'public' suits Laravel and
     * Symfony; use 'web' for Drupal, or '' to serve the worktree root itself.
     */
    // 'docroot_suffix' => 'public',

    /*
     * ServerName for each vhost. %s is replaced with the service slug.
     */
    // 'server_name_pattern' => 'worktree-%s.local',

    /*
     * Directory, relative to repo_root, that the "create a new worktree"
     * command puts worktrees in.
     */
    // 'worktree_dir' => '.worktrees',

    /*
     * Accounts, comma-separated, whose folders inside a worktree Remove may
     * take over (through the root helper) so it can delete what the web server
     * created. install.sh adds the User Apache runs as. Rerun install.sh after
     * changing this; never list a person's account.
     */
    // 'web_users' => 'www-data,daemon,apache,http',

    /*
     * Directories a fresh worktree needs but git will not bring across, because
     * the project ignores them outright. Laravel's defaults are below; without
     * bootstrap/cache, composer install dies in its post-autoload-dump hook.
     * Use an empty array for a project that needs none.
     */
    // 'writable_dirs' => [
    //     'bootstrap/cache',
    //     'storage/framework/cache/data',
    //     'storage/framework/sessions',
    //     'storage/framework/views',
    //     'storage/logs',
    // ],

    /*
     * Mode applied to those directories. Apache usually runs as its own
     * account, so the checkout's owner alone is rarely enough.
     */
    // 'writable_mode' => '777',

    /*
     * Where install.sh puts the privileged helper.
     */
    // 'helper_path' => '/usr/local/bin/worktree-apply',

    /*
     * Host names the app may be opened under. IP addresses, localhost and this
     * machine's own name always work; any other name is refused, which stops
     * DNS rebinding. Add a DNS name you point at this machine.
     */
    // 'allowed_hosts' => ['worktrees.team.lan'],

    /*
     * Cleanup. A worktree is offered for removal when its branch is merged into
     * base_branch (default: the main checkout's branch) or its remote branch is
     * gone, nothing is uncommitted, and it has had no commit for this many days.
     */
    // 'base_branch' => 'develop',
    // 'cleanup_idle_days' => 30,

    /*
     * Where Apache writes the worktree vhost logs, if not ServerRoot/logs.
     */
    // 'log_dir' => '/var/log/apache2',

    /*
     * Maintenance and create jobs: how long one may run, and folders to add to
     * PATH when the manager's own PATH lacks composer or npm.
     */
    // 'job_timeout' => 1800,

    /*
     * Path requested to check that a running service answers.
     */
    // 'health_path' => '/up',
    // 'extra_path' => ['/home/alice/.nvm/versions/node/v22.1.0/bin'],

];

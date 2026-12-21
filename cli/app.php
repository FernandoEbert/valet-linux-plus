<?php

use ConsoleComponents\Writer;
use Illuminate\Container\Container;
use Silly\Application;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Valet\Drivers\ValetDriver;
use Valet\Exceptions\ConfigurationException;
use Valet\Exceptions\VersionException;
use Valet\Facades\CommandLine;
use Valet\Facades\Configuration;
use Valet\Facades\DevTools;
use Valet\Facades\DnsMasq;
use Valet\Facades\Filesystem;
use Valet\Facades\Interact;
use Valet\Facades\Mailpit;
use Valet\Facades\Mysql;
use Valet\Facades\Nginx;
use Valet\Facades\Ngrok;
use Valet\Facades\PhpFpm;
use Valet\Facades\Releases;
use Valet\Facades\Requirements;
use Valet\Facades\Services;
use Valet\Facades\Site;
use Valet\Facades\SiteDriver;
use Valet\Facades\SiteIsolate;
use Valet\Facades\SiteLink;
use Valet\Facades\SiteNginxOverride;
use Valet\Facades\SiteProxy;
use Valet\Facades\SiteSecure;
use Valet\Facades\StateReporter;
use Valet\Facades\Supervisor;
use Valet\Facades\SupervisorJobs;
use Valet\Facades\Valet;
use Valet\Facades\ValetRedis;

/**
 * Load correct autoloader depending on install location.
 */
if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
} elseif (file_exists(__DIR__ . '/../../../autoload.php')) {
    require_once __DIR__ . '/../../../autoload.php';
} else {
    require_once getenv('HOME') . '/.composer/vendor/autoload.php';
}

/**
 * Create the application.
 */
Container::setInstance(new Container());
Container::getInstance()->singleton(\Valet\Interact::class);
$version = '2.7.0';

$app = new Application('ValetLinux+', $version);

/**
 * Detect environment.
 */
Valet::environmentSetup();
Valet::migrateConfig();

/**
 * Install valet required services
 */
$app->command('install [--ignore-selinux] [--mariadb] [--services=]', function (
    bool $ignoreSELinux,
    bool $mariadb,
    ?string $services,
    InputInterface $input
) {
    Interact::setInteractive($input->isInteractive());
    Writer::info('Installing valet services');

    passthru(dirname(__FILE__) . '/scripts/update.sh'); // Clean up cruft
    Requirements::setIgnoreSELinux($ignoreSELinux)->check();
    Configuration::install();

    $installedEngine = Mysql::installedEngine();
    $forcesMariaDB = Mysql::forcesMariaDB();

    // Supervisor is not packaged everywhere (Solus) or needs an extra repository (EPEL on RHEL and its rebuilds).
    $unavailable = Supervisor::isAvailable() ? [] : ['supervisor'];
    if ($unavailable !== [] && ($reason = Supervisor::unavailableReason()) !== null) {
        Writer::warn($reason);
    }
    $installOptions = Services::installOptions($forcesMariaDB, $unavailable);

    $optional = $services !== null
        ? Services::parseList($services)
        : Interact::multiselect(
            label: 'Which optional services do you want to install? (Nginx, PHP-FPM and DnsMasq are always installed)',
            options: $installOptions,
            default: array_values(array_intersect(
                Services::installDefaults($installedEngine, $forcesMariaDB),
                array_keys($installOptions)
            )),
            exclusive: \Valet\Services::EXCLUSIVE,
            hint: 'Space toggles an option. MySQL and MariaDB are mutually exclusive.',
        );

    if (in_array('supervisor', $optional, true) && $unavailable !== []) {
        Writer::error(Supervisor::unavailableReason() ?? 'Supervisor is not packaged for this distribution.');

        return 1;
    }

    if ($unknown = Services::unknown($optional)) {
        Writer::error(sprintf(
            'Unknown service(s): %s. Available: %s.',
            implode(', ', $unknown),
            implode(', ', array_keys(\Valet\Services::OPTIONAL))
        ));

        return 1;
    }

    if ($conflicts = Services::conflicts($optional)) {
        Writer::error(sprintf('Only one of [%s] can be installed.', implode(', ', $conflicts[0])));

        return 1;
    }

    // `--mariadb` keeps working as a shortcut, and MySQL-less distributions always get MariaDB.
    if ($mariadb && Services::selectedDatabaseEngine($optional) === null) {
        $optional[] = 'mariadb';
    }
    $optional = Services::withDatabaseEngine($optional, ($mariadb || $forcesMariaDB) ? 'mariadb' : null);

    $engine = Services::selectedDatabaseEngine($optional);
    if ($engine !== null && $installedEngine !== null && $engine !== $installedEngine) {
        Writer::warn(sprintf(
            '%s is already installed and will be kept; uninstall it first to switch to %s.',
            \Valet\Services::OPTIONAL[$installedEngine],
            \Valet\Services::OPTIONAL[$engine]
        ));
        $optional = Services::withDatabaseEngine($optional, $installedEngine);
        $engine = $installedEngine;
    }

    $optional = Services::setEnabledOptional($optional);

    Nginx::install();
    PhpFpm::install();
    DnsMasq::install(Configuration::get('domain'));

    if (in_array('mailpit', $optional, true)) {
        Mailpit::install();
    }

    if (in_array('redis', $optional, true)) {
        ValetRedis::install();
    }

    if (in_array('supervisor', $optional, true)) {
        try {
            Supervisor::install();
        } catch (\DomainException $exception) { // @phpstan-ignore catch.neverThrown (thrown behind the facade)
            Writer::error('Supervisor was not installed: ' . $exception->getMessage());
            $optional = Services::setEnabledOptional(array_diff($optional, ['supervisor']));
        }
    } else {
        // Deselected: stop and remove the service; the jobs stay for a later install.
        Supervisor::uninstall();
    }

    Nginx::restart();

    if ($engine !== null) {
        Mysql::install($engine === 'mariadb');
    }

    if (in_array('ngrok', $optional, true)) {
        Ngrok::install();
    }

    Valet::symlinkToUsersBin();

    Writer::info('Valet installed successfully!');

    $canLinkValetPhp = Writer::confirm('Do you want to link valet\'s php binary?', true);
    if ($canLinkValetPhp) {
        Valet::symlinkPhpToUsersBin();
    }

    if ($canLinkValetPhp) {
        Writer::info('Valet executable php helper is linked to /usr/local/bin/php.');
    }
})->descriptions('Install the Valet services', [
    '--ignore-selinux' => 'Skip SELinux checks',
    '--mariadb'        => 'Install MariaDB instead of MySQL (implies the database service)',
    '--services'       => 'Comma separated optional services to install, skipping the prompt (mailpit,mysql|mariadb,redis,ngrok,supervisor); empty for none',
]);

/**
 * Most commands are available only if valet is installed.
 */
if (is_dir(VALET_HOME_PATH)) {
    /**
     * Prune missing directories and symbolic links on every command.
     */
    try {
        Configuration::prune();
    } catch (ConfigurationException $exception) {
        Writer::error($exception->getMessage());

        exit(1);
    }
    Site::pruneLinks();

    /**
     * Start the daemon services.
     */
    $app->command('start [services]*', function (array $services) {
        Services::restart($services);

        Writer::info($services === [] ? 'Valet services have been started.' : 'Specified Valet services have been started.');
    })->descriptions('Start the Valet services');

    /**
     * Restart the daemon services.
     */
    $app->command('restart [services]*', function (array $services) {
        Services::restart($services);

        Writer::info($services === [] ? 'Valet services have been restarted.' : 'Specified Valet services have been restarted.');
    })->descriptions('Restart the Valet services');

    /**
     * Stop the daemon services.
     */
    $app->command('stop [services]*', function (array $services) {
        Services::stop($services);

        Writer::info($services === [] ? 'Valet services have been stopped.' : 'Specified Valet services have been stopped.');
    })->descriptions('Stop the Valet services');

    /**
     * Uninstall Valet entirely.
     */
    $app->command('uninstall', function () {
        Nginx::uninstall();
        PhpFpm::uninstall();
        DnsMasq::uninstall();
        Mailpit::uninstall();
        Supervisor::uninstall();
        Configuration::uninstall();
        Valet::uninstall();

        Writer::info('Valet has been uninstalled.');
    })->descriptions('Uninstall the Valet services');

    /**
     * Stop a `supervisor:*` command when Supervisor was not enabled through `valet install`.
     */
    $supervisorEnabled = static function (): bool {
        if (Services::isEnabled('supervisor') && Supervisor::isInstalled()) {
            return true;
        }

        Writer::error(sprintf(
            'Supervisor is not enabled. Run `valet install` and select it, or `valet install --services=%s`.',
            implode(',', array_unique([...Services::enabledOptional(), 'supervisor']))
        ));

        return false;
    };

    /**
     * Render the Supervisor jobs again after the PHP of a site or the global version changed:
     * `update` restarts only the jobs whose PHP binary changed.
     */
    $refreshSupervisorJobs = static function (): void {
        if (!Services::isEnabled('supervisor') || !Supervisor::isInstalled()) {
            return;
        }

        try {
            $result = SupervisorJobs::apply();
        } catch (\DomainException $exception) { // @phpstan-ignore catch.neverThrown (thrown behind the facade)
            Writer::warn($exception->getMessage());

            return;
        }

        if ($result['changed'] !== []) {
            Writer::info(sprintf('Supervisor job(s) updated for the new PHP version: %s.', implode(', ', $result['changed'])));
        }

        foreach ($result['errors'] as $name => $error) {
            Writer::warn(sprintf('The Supervisor job [%s] was not updated: %s', $name, $error));
        }
    };

    /**
     * Warn about Supervisor jobs left running in a directory that Valet no longer serves.
     */
    $warnSupervisorJobsInside = static function (string $path): void {
        try {
            $jobs = SupervisorJobs::inside($path);
        } catch (\DomainException) { // @phpstan-ignore catch.neverThrown (thrown behind the facade)
            return;
        }

        if ($jobs !== []) {
            Writer::warn(sprintf(
                'The Supervisor job(s) [%s] run inside [%s] and keep running. Remove them with `valet supervisor:remove <job>`.',
                implode(', ', $jobs),
                $path
            ));
        }
    };

    /**
     * Render the services table shared by `status` and `state`.
     * @param array<int, array{name: string, unit: string, active: bool|null}> $services
     */
    $renderServices = static function (array $services): void {
        Writer::table(['Service', 'Unit', 'Status'], array_map(static fn (array $service): array => [
            $service['name'],
            $service['unit'],
            match ($service['active']) {
                true => 'running',
                false => 'stopped',
                null => 'not installed',
            },
        ], $services));
    };

    /**
     * Display the status of the Valet services.
     */
    $app->command('status', function () use ($renderServices) {
        $renderServices(StateReporter::enabledServices());
    })->descriptions('View Valet service status');

    /**
     * Snapshot of the whole Valet environment (services, PHP, paths and sites).
     */
    $app->command('state [--json]', function (bool $json, OutputInterface $output) use ($version, $renderServices) {
        $state = StateReporter::state($version);

        if ($json) {
            $output->writeln(
                json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW
            );

            return;
        }

        Writer::twoColumnDetail('Domain', $state['domain']);
        Writer::twoColumnDetail('PHP (global)', $state['php']['global']);
        Writer::twoColumnDetail('PHP (CLI)', (string)($state['php']['cli']['version'] ?? '-'));

        $renderServices($state['services']);

        Writer::table(['Site', 'Type', 'PHP', 'Driver', 'SSL', 'Path'], array_map(fn (array $site) => [
            $site['url'],
            $site['type'],
            $site['php'] ?? '-',
            ($site['driver'] ?? null) === null
                ? '-'
                : SiteDriver::name($site['driver'])
                    . ($site['driver'] === ($site['pinned_driver'] ?? null) ? ' (pinned)' : ''),
            $site['secure'] ? '✓' : '✕',
            $site['path'] ?? $site['proxy_host'],
        ], $state['sites']));
    })->descriptions('Display a snapshot of the Valet environment', [
        '--json' => 'Output the snapshot as JSON (schema documented by its "schema_version" key)',
    ]);

    /**
     * Determine if this is the latest release of Valet.
     */
    $app->command('is-latest', function () use ($version) {
        if (Valet::onLatestVersion($version)) {
            Writer::info('YES');
        } else {
            Writer::info('NO');
        }
    })->descriptions('Determine if this is the latest version of Valet');

    /**
     * Update Valet to the latest release, or to the version picked from the published ones.
     */
    $app->command('update [release]', function (?string $release, InputInterface $input) use ($version) {
        Interact::setInteractive($input->isInteractive());

        $installed = $version;
        $script = __DIR__ . '/scripts/update.sh';

        try {
            $releases = Releases::all();
        } catch (VersionException $e) {
            Writer::error($e->getMessage());

            return 1;
        }

        if ($release !== null) {
            $target = Releases::resolve($release, $releases);

            if ($target === null) {
                Writer::error(sprintf(
                    'Version [%s] is not a published release of Valet Linux+. Available: %s.',
                    $release,
                    implode(', ', $releases)
                ));

                return 1;
            }
        } else {
            $options = Releases::upgradeOptions($installed, $releases);

            if ($options === []) {
                Writer::info('You have the latest version of Valet Linux+');
                CommandLine::passthru($script); // Clean up cruft

                return 0;
            }

            // Without a terminal the prompt answers with its default, which keeps `valet update` scriptable.
            $choice = Interact::select(
                label: 'Which version of Valet Linux+ do you want to install?',
                options: $options,
                default: \Valet\Releases::LATEST,
                hint: "Currently installed: $installed",
            );
            $target = Releases::resolve($choice ?? \Valet\Releases::LATEST, $releases);

            if ($target === null) {
                Writer::error('Could not determine the version to install.');

                return 1;
            }
        }

        if (version_compare($target, $installed, '==')) {
            Writer::info("Valet Linux+ $installed is already installed");
            CommandLine::passthru($script); // Clean up cruft

            return 0;
        }

        Writer::warn(sprintf(
            '%s Valet Linux+ from %s to %s...',
            version_compare($target, $installed, '<') ? 'Downgrading' : 'Updating',
            $installed,
            $target
        ));
        CommandLine::passthru($script . ' update ' . escapeshellarg($target));

        return 0;
    })->descriptions('Update Valet Linux+ to the latest or a chosen release and clean up cruft', [
        'release' => 'The release to install: "latest", a minor like 2.3 (its newest patch) or an exact version like 2.3.0. Omit it to choose from a menu',
    ]);

    /**
     * Get or set the domain currently being used by Valet.
     */
    $app->command('domain [domain]', function ($domain = null) {
        if ($domain === null) {
            Writer::info(sprintf('Your current Valet domain is [%s].', Configuration::get('domain')));

            return;
        }

        DnsMasq::updateDomain($domain = trim($domain, '.'));
        $oldDomain = Configuration::get('domain');

        Configuration::set('domain', $domain);
        SiteSecure::reSecureForNewDomain($oldDomain, $domain);
        PhpFpm::restart();
        Nginx::restart();

        Writer::info('Your Valet domain has been updated to [' . $domain . '].');
    })->descriptions('Get or set the domain used for Valet sites');

    /**
     * Get or set the port number currently being used by Valet.
     */
    $app->command('port [port] [--https]', function ($port, $https) {
        if ($port === null) {
            Writer::info('Current Nginx port (HTTP): ' . Configuration::get('port', 80));
            Writer::info('Current Nginx port (HTTPS): ' . Configuration::get('https_port', 443));

            return;
        }

        $port = trim($port);

        if ($https) {
            Configuration::set('https_port', $port);
        } else {
            Nginx::updatePort($port);
            Configuration::set('port', $port);
        }

        SiteSecure::regenerateSecuredSitesConfig();

        Nginx::restart();
        PhpFpm::restart();

        $protocol = $https ? 'HTTPS' : 'HTTP';
        Writer::info("Your Nginx $protocol port has been updated to [$port].");
    })->descriptions('Get or set the port number used for Valet sites');

    /**
     * Determine which Valet driver the current directory is using.
     */
    $app->command('which', function () {
        $directory = (string)getcwd();
        $site = Site::nameForDirectory($directory);

        $pinned = $site === null ? null : SiteDriver::pinned($site);
        $driver = $pinned === null ? null : ValetDriver::resolve($pinned);
        $isPinned = $driver !== null;

        $driver ??= ValetDriver::assign($directory, $site ?? basename($directory), '/');

        if ($driver) {
            Writer::info(
                'This site is served by [' . get_class($driver) . ']'
                . ($isPinned ? ', pinned with `valet driver`.' : '.')
            );
        } else {
            Writer::warn('Valet could not determine which driver to use for this site.');
        }
    })->descriptions('Determine which Valet driver serves the current working directory');

    /**
     * Pin the Valet driver that serves a site, instead of detecting it on every request.
     */
    $app->command('driver [driver] [--site=] [--auto]', function (
        ?string $driver,
        ?string $site,
        bool $auto,
        InputInterface $input
    ) {
        Interact::setInteractive($input->isInteractive());

        if ($auto && $driver !== null) {
            Writer::error('Pass a driver or --auto, not both.');

            return 1;
        }

        $site = $site ?: Site::nameForDirectory((string)getcwd());
        if ($site === null) {
            Writer::error('The current directory is not served by Valet. Use --site to choose a site.');

            return 1;
        }

        try {
            $url = Site::getSiteUrl($site);
        } catch (\DomainException $exception) { // @phpstan-ignore catch.neverThrown (thrown behind the facade)
            Writer::error($exception->getMessage());

            return 1;
        }

        $site = SiteDriver::siteName($url);
        $pinned = SiteDriver::pinned($site);
        $pinned = $pinned !== null && SiteDriver::isAvailable($pinned) ? $pinned : null;
        $detected = SiteDriver::detected((string)Site::sitePath($url), $site);
        $automatic = 'auto';

        if (!$auto && $driver === null && Interact::isInteractive()) {
            $options = [$automatic => 'Automatic detection'];
            foreach (SiteDriver::available() as $available) {
                $id = $available['id'];
                $options[$id] = SiteDriver::label($id) . ($id === $detected ? ' (detected)' : '');
            }

            $hint = match (true) {
                $pinned !== null   => sprintf('[%s] is pinned to %s.', $site, SiteDriver::label($pinned)),
                $detected !== null => sprintf('[%s] is detected as %s.', $site, SiteDriver::label($detected)),
                default            => '',
            };

            $driver = Interact::select(
                label: 'Which driver should serve this site?',
                options: $options,
                default: $pinned ?? (isset($options[(string)$detected]) ? $detected : $automatic),
                hint: $hint,
            );
            $auto = $driver === $automatic;
        }

        if ($auto) {
            SiteDriver::unpin($site);
            Writer::info(sprintf(
                'The site [%s] now detects its driver automatically%s.',
                $site,
                $detected !== null ? ' (currently ' . SiteDriver::label($detected) . ')' : ''
            ));

            return 0;
        }

        if ($driver === null) {
            $current = $pinned ?? $detected;

            if ($current === null) {
                Writer::warn(sprintf('Valet could not determine which driver to use for [%s].', $site));

                return 0;
            }

            Writer::info(sprintf(
                'The site [%s] is served by the %s driver (%s).',
                $site,
                SiteDriver::label($current),
                $pinned !== null ? 'pinned' : 'detected automatically'
            ));

            return 0;
        }

        $id = SiteDriver::find($driver);
        if ($id === null) {
            Writer::error(sprintf(
                'The [%s] driver does not exist. Available drivers: %s.',
                $driver,
                implode(', ', array_column(SiteDriver::available(), 'name'))
            ));

            return 1;
        }

        SiteDriver::pin($site, $id);
        Writer::info(sprintf(
            'The site [%s] is now served by the %s driver. Run `valet driver --auto` to detect it again.',
            $site,
            SiteDriver::label($id)
        ));

        return 0;
    })->descriptions('Pin the Valet driver that serves a site (asks which one when no driver is given)', [
        'driver'  => 'The driver to pin; e.g. wordpress, laravel or Specific\WordPressValetDriver',
        '--site'  => 'Specify the site to change (e.g. if the site isn\'t linked as its directory name)',
        '--auto'  => 'Remove the pin, so Valet detects the driver again',
    ]);

    /**
     * Add the current working directory to paths configuration.
     */
    $app->command('park [path]', function ($path = null) {
        $path = $path ?: getcwd();
        Configuration::addPath($path);

        Writer::info("The [$path] directory has been added to Valet's paths.");
    })->descriptions('Register the current working (or specified) directory with Valet');

    /**
     * Display all the registered paths.
     */
    $app->command('paths', function () {
        $paths = Configuration::get('paths');

        if (count($paths) > 0) {
            $paths = array_map(function ($path) {
                return [$path];
            }, $paths);

            Writer::table(['Path'], $paths);
        } else {
            Writer::warn('No paths have been registered.');
        }
    })->descriptions('Get all of the paths registered with Valet');

    /**
     * Remove the current working directory from paths configuration.
     */
    $app->command('forget [path]', function ($path = null) use ($warnSupervisorJobsInside) {
        $path = $path ?: getcwd();
        Configuration::removePath($path);
        $warnSupervisorJobsInside((string)(realpath((string)$path) ?: $path));

        Writer::info("The [$path] directory has been removed from Valet's paths.");
    })->descriptions('Remove the current working (or specified) directory from Valet\'s list of paths');

    /**
     * Create Nginx proxy config for the specified domain.
     */
    $app->command('proxy [domain] [host] [--secure]', function ($domain, $host, $secure) {
        if ($domain === null) {
            Writer::error('Please provide domain');
            return;
        }

        if ($host === null) {
            Writer::error('Please provide host');
            return;
        }

        if (!preg_match('~^https?://.*$~', $host)) {
            Writer::error(sprintf('"%s" is not a valid URL', $host));
            return;
        }

        $tld = Configuration::get('domain');

        if (!str_ends_with($domain, '.' . $tld)) {
            $domain .= '.' . $tld;
        }

        SiteProxy::proxyCreate($domain, $host, $secure);
        Nginx::restart();

        $protocol = $secure ? 'https' : 'http';

        Writer::info('Valet will now proxy [' . $protocol . '://' . $domain . '] traffic to [' . $host . '].');
    })->descriptions('Create an Nginx proxy site for the specified host. Useful for docker, node etc.', [
        '--secure' => 'Create a proxy with a trusted TLS certificate',
    ]);

    /**
     * Delete Nginx proxy config.
     */
    $app->command('unproxy [domain]', function ($domain) {
        if ($domain === null) {
            Writer::error('Please provide domain');
            return;
        }

        $tld = Configuration::get('domain');
        if (!str_ends_with($domain, '.' . $tld)) {
            $domain .= '.' . $tld;
        }

        SiteSecure::unsecure($domain);
        Nginx::restart();

        Writer::info('Valet will no longer proxy [' . $domain . '].');
    })->descriptions('Delete an Nginx proxy config.');

    /**
     * Display all the sites that are proxies.
     */
    $app->command('proxies', function () {
        $proxies = SiteProxy::proxies();

        Writer::table(['URL', 'SSL', 'Host'], $proxies->all());
    })->descriptions('Display all of the proxy sites');

    /**
     * Register a symbolic link with Valet.
     */
    $app->command('link [name]', function ($name) {
        $name = $name ?: basename(getcwd());
        $linkPath = SiteLink::link(getcwd(), $name);

        Writer::info('A [' . $name . '] symbolic link has been created in [' . $linkPath . '].');
    })->descriptions('Link the current working directory to Valet');

    /**
     * Unlink a link from the Valet links directory.
     */
    $app->command('unlink [name]', function ($name) use ($warnSupervisorJobsInside) {
        $name = $name ?: basename(getcwd());
        $path = Site::sitePath($name);
        SiteLink::unlink($name);
        if ($path !== null) {
            $warnSupervisorJobsInside($path);
        }
        // A later link with the same name must not inherit the driver pinned to this project
        SiteDriver::unpin($name);

        Writer::info('The [' . $name . '] symbolic link has been removed.');
    })->descriptions('Remove the specified Valet link');

    /**
     * Display all the registered symbolic links.
     */
    $app->command('links', function () {
        $links = SiteLink::links();

        Writer::table(['URL', 'SSL', 'Path'], $links->all());
    })->descriptions('Display all of the registered Valet links');

    /**
     * Secure the given domain with a trusted TLS certificate.
     */
    $app->command('secure [domain]', function ($domain = null) {
        $url = ($domain ?: basename(getcwd()));
        $url = Configuration::parseDomain($url);

        SiteSecure::secure($url);
        Nginx::restart();

        Writer::info('The [' . $url . '] site has been secured with a fresh TLS certificate.');
    })->descriptions('Secure the given domain with a trusted TLS certificate');

    /**
     * Stop serving the given domain over HTTPS and remove the trusted TLS certificate.
     */
    $app->command('unsecure [domain]', function ($domain = null) {
        $url = ($domain ?: basename(getcwd()));
        $url = Configuration::parseDomain($url);

        SiteSecure::unsecure($url, true);
        Nginx::restart();

        Writer::info('The [' . $url . '] site will now serve traffic over HTTP.');
    })->descriptions('Stop serving the given domain over HTTPS and remove the trusted TLS certificate');

    /**
     * Determine if the site is secured or not.
     */
    $app->command('secured [site]', function ($site) {
        $site = $site ?: basename(getcwd());
        $site = Configuration::parseDomain($site);

        if (SiteSecure::secured()->contains($site)) {
            Writer::info("$site is secured.");
            return;
        }

        Writer::info("$site is not secured.");
    })->descriptions('Determine if the site is secured or not');

    /**
     * Publish Valet's default Nginx config of the site into the project, to be customized.
     */
    $app->command('nginx:publish [site] [--force]', function ($site, $force) {
        try {
            $url = Site::getSiteUrl($site ?: '.');
            $path = SiteNginxOverride::publish($url, (bool)$force);
        } catch (\DomainException $exception) { // @phpstan-ignore catch.neverThrown (thrown behind the facade)
            Writer::error($exception->getMessage());
            return 1;
        }

        Writer::info(sprintf('Nginx config of [%s] published to [%s].', $url, $path));
        Writer::info('Customize it and run `valet nginx` to activate it.');

        return 0;
    })->descriptions('Publish the default Nginx config of the site into "<project>/nginx/<site>.conf"', [
        'site'    => 'The site to publish (defaults to the current directory)',
        '--force' => 'Overwrite the project config if it already exists',
    ]);

    /**
     * Activate the project Nginx config of the site.
     */
    $app->command('nginx [site]', function ($site) {
        try {
            $url = Site::getSiteUrl($site ?: '.');
            $path = SiteNginxOverride::apply($url);
        } catch (\DomainException $exception) { // @phpstan-ignore catch.neverThrown (thrown behind the facade)
            Writer::error($exception->getMessage());
            return 1;
        }

        Nginx::restart();

        Writer::info(sprintf('The [%s] site is now served by [%s].', $url, $path));

        return 0;
    })->descriptions('Activate the project Nginx config ("<project>/nginx/<site>.conf") of the site', [
        'site' => 'The site to activate (defaults to the current directory)',
    ]);

    /**
     * Deactivate the project Nginx config of the site.
     */
    $app->command('nginx:reset [site]', function ($site) {
        try {
            $url = Site::getSiteUrl($site ?: '.');
        } catch (\DomainException $exception) { // @phpstan-ignore catch.neverThrown (thrown behind the facade)
            Writer::error($exception->getMessage());
            return 1;
        }

        SiteNginxOverride::reset($url);
        Nginx::restart();

        Writer::info(sprintf('The [%s] site is now served by the default Valet config.', $url));

        return 0;
    })->descriptions('Deactivate the project Nginx config of the site and restore the default Valet config', [
        'site' => 'The site to reset (defaults to the current directory)',
    ]);

    /**
     * Change the PHP version to the desired one.
     */
    $app->command('use [preferredVersion] [--update-cli] [--ignore-ext]', function (
        $preferredVersion = null,
        $updateCli = null,
        $ignoreExt = null
    ) use ($refreshSupervisorJobs) {
        $preferredVersion = PhpFpm::normalizePhpVersion($preferredVersion);
        $isValid = PhpFpm::validateVersion($preferredVersion);
        if (!$isValid) {
            Writer::error(
                sprintf(
                    "Invalid version [%s] used. Supported versions are: %s",
                    $preferredVersion,
                    implode(', ', \Valet\PhpFpm::SUPPORTED_PHP_VERSIONS)
                )
            );
            Writer::info(
                sprintf(
                    'You can still use any version from [%s] list using `valet isolate` command',
                    implode(', ', \Valet\PhpFpm::ISOLATION_SUPPORTED_PHP_VERSIONS)
                )
            );
            return;
        }

        PhpFpm::switchVersion($preferredVersion, $updateCli, $ignoreExt);
        Writer::info(sprintf('PHP version successfully changed to [%s]', $preferredVersion));
        $refreshSupervisorJobs();
    })->descriptions(
        sprintf(
            'Set the PHP version to use, enter "default" or leave empty to use version: %s',
            PHP_VERSION
        ),
        [
            '--update-cli'    => 'Updates CLI version as well',
            '--ignore-ext'    => 'Installs extension with selected php version',
        ]
    );

    /**
     * List MySQL Database.
     */
    $app->command('db:list', function () {
        $databases = Mysql::getDatabases();

        Writer::table(['Database'], $databases);
    })->descriptions('List all available database in MySQL/MariaDB');

    /**
     * Create new database in MySQL.
     */
    $app->command('db:create [databaseName]', function ($databaseName) {
        $databaseName = $databaseName ?: basename((string)getcwd());

        $isCreated = Mysql::createDatabase($databaseName);
        if ($isCreated) {
            Writer::info(sprintf('Database [%s] created successfully', $databaseName));
        }
    })->descriptions('Create new database in MySQL/MariaDB');

    /**
     * Drop database in MySQL.
     */
    $app->command('db:drop [databaseName] [-y|--yes]', function ($databaseName, $yes) {
        $databaseName = $databaseName ?: basename((string)getcwd());

        if (!$yes) {
            $confirm = Writer::confirm(sprintf('Are you sure you want to delete [%s] database?', $databaseName));
            if (!$confirm) {
                Writer::warn('Aborted');

                return;
            }
        }
        $isDropped = Mysql::dropDatabase($databaseName);
        if ($isDropped) {
            Writer::info(sprintf('Database [%s] dropped successfully', $databaseName));
        }
    })->descriptions('Drop given database from MySQL/MariaDB');

    /**
     * Reset database in MySQL.
     */
    $app->command('db:reset [databaseName] [-y|--yes]', function ($databaseName, $yes) {
        $databaseName = $databaseName ?: basename((string)getcwd());

        if (!$yes) {
            $confirm = Writer::confirm(sprintf('Are you sure you want to reset [%s] database?', $databaseName));
            if (!$confirm) {
                Writer::warn('Aborted');

                return;
            }
        }
        $dropDB = Mysql::dropDatabase($databaseName);
        if (!$dropDB) {
            Writer::warn('Error resetting database');

            return;
        }

        $isCreated = Mysql::createDatabase($databaseName);

        if (!$isCreated) {
            Writer::warn('Error resetting database');

            return;
        }

        Writer::info(sprintf('Database [%s] reset successfully', $databaseName));
    })->descriptions('Clear all tables for given database in MySQL/MariaDB');

    /**
     * Import database in MySQL.
     *
     * @throws Exception
     */
    $app->command('db:import [databaseName] [dumpFile]', function ($databaseName, $dumpFile) {
        if (!$databaseName) {
            Writer::error('Please provide database name');
            return;
        }
        if (!$dumpFile) {
            Writer::error('Please provide a dump file path');
            return;
        }

        if (!Filesystem::exists($dumpFile)) {
            Writer::error(sprintf('Unable to locate [%s]', $dumpFile));
            return;
        }
        Writer::info('Importing database...');

        Mysql::importDatabase($dumpFile, $databaseName);

        Writer::info(sprintf('Database [%s] imported successfully', $databaseName));
    })->descriptions('Import dump file for selected database in MySQL/MariaDB');

    /**
     * Export database in MySQL.
     */
    $app->command('db:export [databaseName] [--sql]', function ($databaseName, $sql) {
        Writer::info('Exporting database...');
        $databaseName = $databaseName ?: basename((string)getcwd());

        $data = Mysql::exportDatabase($databaseName, $sql);

        Writer::info(sprintf("Database [%s] exported into file %s", $data['database'], $data['filename']));
    })->descriptions('Export selected MySQL/MariaDB database');

    /**
     * Configure valet database user for MySQL/MariaDB.
     */
    $app->command('db:configure [--force]', function ($force) {
        Mysql::configure($force);
    })->descriptions('Configure valet database user for MySQL/MariaDB');

    /**
     * Visual Studio Code IDE Helper Command.
     */
    $app->command('code [folder]', function ($folder) {
        $folder = $folder ?: getcwd();
        DevTools::run($folder, \Valet\DevTools::VS_CODE);
    })->descriptions('Open project in Visual Studio Code');

    /**
     * PHPStorm IDE Helper Command.
     */
    $app->command('ps [folder]', function ($folder) {
        $folder = $folder ?: getcwd();
        DevTools::run($folder, \Valet\DevTools::PHP_STORM);
    })->descriptions('Open project in PHPStorm');

    /**
     * Atom IDE Helper Command.
     */
    $app->command('atom [folder]', function ($folder) {
        $folder = $folder ?: getcwd();
        DevTools::run($folder, \Valet\DevTools::ATOM);
    })->descriptions('Open project in Atom');

    /**
     * Sublime IDE Helper Command.
     */
    $app->command('subl [folder]', function ($folder) {
        $folder = $folder ?: getcwd();
        DevTools::run($folder, \Valet\DevTools::SUBLIME);
    })->descriptions('Open project in Sublime');

    /**
     * Allow the user to change the version of PHP Valet uses to serve the current site.
     */
    $app->command('isolate [phpVersion] [--site=] [--secure]', function (
        ?string $phpVersion,
        ?string $site,
        bool $secure,
        InputInterface $input
    ) use ($refreshSupervisorJobs) {
        Interact::setInteractive($input->isInteractive());
        $currentSite = $site ?: basename((string)getcwd());

        if ($phpVersion === null && $phpVersion = Site::phpRcVersion($currentSite)) {
            Writer::info("Found '$currentSite/.valetphprc' specifying version: $phpVersion");
        }

        if ($phpVersion === null && Interact::isInteractive()) {
            // Preselect the version the site is already isolated with, falling back to Valet's global one.
            $isolatedVersion = SiteIsolate::isolatedPhpVersion(Configuration::parseDomain($currentSite));
            $phpVersion = Interact::select(
                label: 'Which PHP version would you like to use?',
                options: \Valet\PhpFpm::ISOLATION_SUPPORTED_PHP_VERSIONS,
                default: in_array($isolatedVersion, \Valet\PhpFpm::ISOLATION_SUPPORTED_PHP_VERSIONS, true)
                    ? $isolatedVersion
                    : PhpFpm::getCurrentVersion(),
                hint: $isolatedVersion !== null ? "[$currentSite] is currently isolated with PHP $isolatedVersion." : '',
            );
        }

        if ($phpVersion === null) {
            Writer::warn('Please select version to isolate');

            return;
        }

        if ($site) {
            $sites = [$site];
        } else {
            $servedSites = Site::servedSites()->keys()->map(fn (int|string $name): string => (string)$name)->all();
            $sites = Interact::multiselect(
                label: 'Which sites would you like to isolate?',
                options: $servedSites,
                default: (in_array($currentSite, $servedSites, true) || !Interact::isInteractive()) ? [$currentSite] : [],
            );
        }

        if ($sites === []) {
            Writer::warn('No site selected to isolate');

            return;
        }

        $secured = SiteSecure::secured();

        foreach ($sites as $siteName) {
            $siteName = (string)$siteName;
            $isSecure = $secure || $secured->contains(Configuration::parseDomain($siteName));

            if (SiteIsolate::isolateDirectory($siteName, $phpVersion, $isSecure)) {
                Writer::info(sprintf('The site [%s] is now using %s.', $siteName, $phpVersion));
            }
        }

        $refreshSupervisorJobs();
    })->descriptions('Change the version of PHP used by Valet to serve the current working directory', [
        'phpVersion' => 'The PHP version you want to use; e.g php@8.1',
        '--site'       => 'Specify the site to isolate (e.g. if the site isn\'t linked as its directory name)',
        '--secure'   => 'Create a isolated site with a trusted TLS certificate',
    ]);

    /**
     * Allow the user to un-do specifying the version of PHP Valet uses to serve the current site.
     */
    $app->command('unisolate [--site=]', function ($site = null) use ($refreshSupervisorJobs) {
        if (!$site) {
            $site = basename((string)getcwd());
        }

        SiteIsolate::unIsolateDirectory($site);

        Writer::info(sprintf('The site [%s] is now using the default PHP version.', $site));
        $refreshSupervisorJobs();
    })->descriptions('Stop customizing the version of PHP used by Valet to serve the current working directory', [
        '--site' => 'Specify the site to un-isolate (e.g. if the site isn\'t linked as its directory name)',
    ]);

    /**
     * List isolated sites.
     */
    $app->command('isolated', function () {
        $sites = SiteIsolate::isolatedDirectories();

        Writer::table(['URL', 'SSL', 'PHP Version'], $sites->all());
    })->descriptions('List all sites using isolated versions of PHP.');

    /**
     * Get the PHP executable path for a site.
     */
    $app->command('which-php [site]', function ($site) {
        $site = basename($site ?: (string)getcwd());
        $domain = Configuration::parseDomain($site);
        $phpVersion = SiteIsolate::isolatedPhpVersion($domain);

        if (!$phpVersion) {
            $phpVersion = Site::phpRcVersion($site ?: basename(getcwd()));
        }

        echo PhpFpm::getPhpExecutablePath($phpVersion);
    })->descriptions('Get the PHP executable path for a given site', [
        'site' => 'The site to get the PHP executable path for',
    ]);

    /**
     * Proxy commands through to an isolated site's version of PHP.
     */
    $app->command('php [--site=] [command]', function () {
        Writer::warn(
            'It looks like you are running `cli/valet.php` directly;
            please use the `valet` script in the project root instead.'
        );
    })->descriptions("Proxy PHP commands with isolated site's PHP executable", [
        'command' => "Command to run with isolated site's PHP executable",
        '--site'  => 'Specify the site to use to get the PHP version',
    ]);

    /**
     * Proxy commands through to an isolated site's version of Composer.
     */
    $app->command('composer [--site=] [command]', function () {
        Writer::warn('It looks like you are running `cli/valet.php` directly;
        please use the `valet` script in the project root instead.');
    })->descriptions("Proxy Composer commands with isolated site's PHP executable", [
        'command' => "Composer command to run with isolated site's PHP executable",
        '--site'  => 'Specify the site to use to get the PHP version',
    ]);

    /**
     * The command given to `supervisor:new` / `supervisor:edit`: a single argument is taken as is (a quoted
     * command), several are joined, quoting the ones with spaces or shell characters.
     * @param array<int, string> $words
     */
    $joinSupervisorCommand = static function (array $words): string {
        if (count($words) === 1) {
            return trim($words[0]);
        }

        return implode(' ', array_map(
            static fn (string $word): string => preg_match('/^[\w@%+=:,.\/-]+$/', $word) === 1 ? $word : escapeshellarg($word),
            $words
        ));
    };

    /**
     * The `--php` option: auto (the PHP of the project), none (the command is left as is) or a version.
     */
    $parseSupervisorPhp = static function (?string $php): ?string {
        $value = strtolower(trim((string)$php));

        if ($php === null || $value === \Valet\SupervisorJobs::PHP_AUTO) {
            return \Valet\SupervisorJobs::PHP_AUTO;
        }

        if ($value === 'none') {
            return null;
        }

        $version = PhpFpm::normalizePhpVersion($value);
        if ($version === '') {
            throw new InvalidArgumentException(sprintf('Invalid --php [%s]: use auto, none or a version such as 8.3.', $php));
        }

        return $version;
    };

    $parseSupervisorNumprocs = static function (string $value): int {
        if (ctype_digit($value) !== true) {
            throw new InvalidArgumentException(sprintf(
                'Invalid --numprocs [%s]: use a number from 1 to %d.',
                $value,
                \Valet\SupervisorJobs::MAX_NUMPROCS
            ));
        }

        return (int)$value;
    };

    /**
     * Report what applying the jobs could not do.
     * @param array{changed: list<string>, errors: array<string, string>} $result
     */
    $reportSupervisorResult = static function (array $result): void {
        foreach ($result['errors'] as $name => $error) {
            Writer::warn(sprintf('The job [%s] was not applied: %s', $name, $error));
        }

        if (!Supervisor::isRunning()) {
            Writer::warn('The Supervisor daemon is not running; the jobs start with `valet start supervisor`.');
        }
    };

    /**
     * "RUNNING 2/5" while any process runs, else the state of the job.
     * @param array{state: string, running: int, numprocs: int} $job
     */
    $supervisorStatusLabel = static function (array $job): string {
        return in_array($job['state'], ['RUNNING', 'PARTIAL'], true)
            ? sprintf('RUNNING %d/%d', $job['running'], $job['numprocs'])
            : $job['state'];
    };

    /**
     * Jobs targeted by `supervisor:start|stop|restart`: the given job, every job, or the jobs of a site
     * (the one of the current directory by default). Null after printing why there is none.
     * @return list<string>|null
     */
    $supervisorTargets = static function (?string $job, ?string $site, bool $all): ?array {
        $jobs = SupervisorJobs::all();

        if ($job !== null) {
            if (SupervisorJobs::find($job) === null) {
                Writer::error(sprintf('The job [%s] does not exist.', $job));

                return null;
            }

            return [$job];
        }

        if ($all) {
            $names = array_values(array_map(static fn (\Valet\SupervisorJob $item): string => $item->name, $jobs));
            if ($names === []) {
                Writer::error('There are no Supervisor jobs.');

                return null;
            }

            return $names;
        }

        $site ??= Site::nameContainingDirectory((string)getcwd());
        if ($site === null) {
            Writer::error('The current directory is not served by Valet. Pass a job, --site or --all.');

            return null;
        }

        $names = array_values(array_map(
            static fn (\Valet\SupervisorJob $item): string => $item->name,
            array_filter($jobs, static fn (\Valet\SupervisorJob $item): bool => Site::nameContainingDirectory($item->directory) === $site)
        ));

        if ($names === []) {
            Writer::error(sprintf('The site [%s] has no Supervisor jobs.', $site));

            return null;
        }

        return $names;
    };

    /**
     * List the Supervisor jobs.
     */
    $app->command('supervisor [--site=] [--json]', function (
        ?string $site,
        bool $json,
        OutputInterface $output
    ) use ($supervisorEnabled, $supervisorStatusLabel) {
        if (!$supervisorEnabled()) {
            return 1;
        }

        $report = SupervisorJobs::report($json);
        $jobs = $site === null
            ? $report['jobs']
            : array_values(array_filter($report['jobs'], static fn (array $job): bool => $job['site'] === $site));

        if ($json) {
            $output->writeln(
                json_encode(['active' => $report['active'], 'jobs' => $jobs], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW
            );

            return 0;
        }

        if (!$report['active']) {
            Writer::warn('The Supervisor daemon is not running. Start it with `valet start supervisor`.');
        }

        if ($jobs === []) {
            Writer::info('No Supervisor jobs. Inside a project, create one with `valet supervisor:new -- php artisan queue:work`.');

            return 0;
        }

        Writer::table(['Job', 'Site', 'Command', 'PHP', 'Status'], array_map(static fn (array $job): array => [
            $job['name'],
            $job['site'] ?? '-',
            $job['command'],
            $job['php_resolved'] ?? '-',
            $supervisorStatusLabel($job),
        ], $jobs));

        return 0;
    })->descriptions('List the Supervisor jobs and their status', [
        '--site' => 'Only list the jobs of the given site',
        '--json' => 'Output the jobs, with their processes, as JSON',
    ]);

    /**
     * Create a Supervisor job in the current project.
     */
    $app->command(
        'supervisor:new [--name=] [--dir=] [--php=] [--numprocs=] [--no-autostart] [--no-autorestart] [--extra=] [--dry-run] [cmd]*',
        function (
            ?string $name,
            ?string $dir,
            ?string $php,
            ?string $numprocs,
            bool $noAutostart,
            bool $noAutorestart,
            ?string $extra,
            bool $dryRun,
            array $cmd,
            InputInterface $input,
            OutputInterface $output
        ) use ($supervisorEnabled, $joinSupervisorCommand, $parseSupervisorPhp, $parseSupervisorNumprocs, $reportSupervisorResult) {
            Interact::setInteractive($input->isInteractive());

            if (!$dryRun && !$supervisorEnabled()) {
                return 1;
            }

            $directory = $dir !== null ? (realpath($dir) ?: $dir) : (string)getcwd();
            /** @var array<int, string> $cmd */
            $command = $joinSupervisorCommand($cmd);

            if ($command === '' && Interact::isInteractive()) {
                $command = trim(Interact::text(
                    label: 'Which command should Supervisor keep running?',
                    placeholder: 'php artisan queue:work'
                ));

                if ($command !== '') {
                    $name ??= Interact::text(label: 'Job name', default: SupervisorJobs::suggestName($directory, $command));
                    $numprocs ??= Interact::text(label: 'How many processes?', default: '1');
                }
            }

            if ($command === '') {
                Writer::error('Pass the command to run after --, e.g. `valet supervisor:new -- php artisan queue:work`.');

                return 1;
            }

            try {
                $job = new \Valet\SupervisorJob(
                    name: $name ?? SupervisorJobs::suggestName($directory, $command),
                    directory: $directory,
                    command: $command,
                    php: $parseSupervisorPhp($php),
                    numprocs: $parseSupervisorNumprocs($numprocs ?? '1'),
                    autostart: !$noAutostart,
                    autorestart: !$noAutorestart,
                    extra: $extra ?? '',
                    createdAt: date(DATE_ATOM),
                );

                if ($dryRun) {
                    $output->writeln(SupervisorJobs::preview($job), OutputInterface::OUTPUT_RAW);

                    return 0;
                }

                $result = SupervisorJobs::create($job);
            } catch (InvalidArgumentException|DomainException $exception) {
                Writer::error($exception->getMessage());

                return 1;
            }

            $version = SupervisorJobs::phpVersion($job);
            Writer::info(sprintf(
                'The job [%s] keeps `%s` running in [%s]%s, with %d process(es).',
                $job->name,
                $job->command,
                $job->directory,
                $version !== null ? ' on PHP ' . $version : '',
                $job->numprocs
            ));
            $reportSupervisorResult($result);

            return 0;
        }
    )->descriptions('Create a Supervisor job that keeps a command running in the current project', [
        'cmd'              => 'The command to keep running, after --; e.g. -- php artisan queue:work --tries=3',
        '--name'           => 'Job name (letters, numbers, _ and -); defaults to the site and the command, e.g. shop-queue-work',
        '--dir'            => 'Directory the command runs in; defaults to the current directory',
        '--php'            => 'PHP that replaces a leading `php`: auto (the PHP of the project, the default), a version such as 8.3, or none',
        '--numprocs'       => 'Number of processes (1 to 50); defaults to 1',
        '--no-autostart'   => 'Do not start the job when the daemon starts',
        '--no-autorestart' => 'Do not restart the job when it exits',
        '--extra'          => 'Additional Supervisor config, as key=value lines',
        '--dry-run'        => 'Only print the Supervisor config of the job',
    ]);

    /**
     * Change a Supervisor job.
     */
    $app->command(
        'supervisor:edit job [--dir=] [--php=] [--numprocs=] [--autostart] [--no-autostart] [--autorestart] [--no-autorestart] [--extra=] [--dry-run] [cmd]*',
        function (
            string $job,
            ?string $dir,
            ?string $php,
            ?string $numprocs,
            bool $autostart,
            bool $noAutostart,
            bool $autorestart,
            bool $noAutorestart,
            ?string $extra,
            bool $dryRun,
            array $cmd,
            OutputInterface $output
        ) use ($supervisorEnabled, $joinSupervisorCommand, $parseSupervisorPhp, $parseSupervisorNumprocs, $reportSupervisorResult) {
            if (!$supervisorEnabled()) {
                return 1;
            }

            $current = SupervisorJobs::find($job);
            if ($current === null) {
                Writer::error(sprintf('The job [%s] does not exist.', $job));

                return 1;
            }

            if (($autostart && $noAutostart) || ($autorestart && $noAutorestart)) {
                Writer::error('Pass either --autostart or --no-autostart (and --autorestart or --no-autorestart), not both.');

                return 1;
            }

            try {
                $changes = [];
                if ($dir !== null) {
                    $changes['directory'] = realpath($dir) ?: $dir;
                }
                /** @var array<int, string> $cmd */
                if ($cmd !== []) {
                    $changes['command'] = $joinSupervisorCommand($cmd);
                }
                if ($php !== null) {
                    $changes['php'] = $parseSupervisorPhp($php);
                }
                if ($numprocs !== null) {
                    $changes['numprocs'] = $parseSupervisorNumprocs($numprocs);
                }
                if ($autostart || $noAutostart) {
                    $changes['autostart'] = $autostart;
                }
                if ($autorestart || $noAutorestart) {
                    $changes['autorestart'] = $autorestart;
                }
                if ($extra !== null) {
                    $changes['extra'] = $extra;
                }

                if ($changes === []) {
                    Writer::warn('Nothing to change: pass the options to change, or the new command after --.');

                    return 1;
                }

                $updated = $current->with($changes);

                if ($dryRun) {
                    $output->writeln(SupervisorJobs::preview($updated), OutputInterface::OUTPUT_RAW);

                    return 0;
                }

                $result = SupervisorJobs::update($updated);
            } catch (InvalidArgumentException|DomainException $exception) {
                Writer::error($exception->getMessage());

                return 1;
            }

            Writer::info(sprintf('The job [%s] was updated and restarted.', $job));
            $reportSupervisorResult($result);

            return 0;
        }
    )->descriptions('Change a Supervisor job; only the given options change', [
        'job'              => 'The job to change',
        'cmd'              => 'The new command, after --',
        '--dir'            => 'Directory the command runs in',
        '--php'            => 'auto (the PHP of the project), a version such as 8.3, or none',
        '--numprocs'       => 'Number of processes (1 to 50)',
        '--autostart'      => 'Start the job when the daemon starts',
        '--no-autostart'   => 'Do not start the job when the daemon starts',
        '--autorestart'    => 'Restart the job when it exits',
        '--no-autorestart' => 'Do not restart the job when it exits',
        '--extra'          => 'Additional Supervisor config, as key=value lines (replaces the current one)',
        '--dry-run'        => 'Only print the Supervisor config of the job',
    ]);

    /**
     * Remove a Supervisor job.
     */
    $app->command('supervisor:remove job [-y|--yes]', function (
        string $job,
        bool $yes,
        InputInterface $input
    ) use ($supervisorEnabled, $reportSupervisorResult) {
        Interact::setInteractive($input->isInteractive());

        if (!$supervisorEnabled()) {
            return 1;
        }

        if (SupervisorJobs::find($job) === null) {
            Writer::error(sprintf('The job [%s] does not exist.', $job));

            return 1;
        }

        if (!$yes && !Interact::confirm(label: sprintf('Remove the job [%s] and stop its processes?', $job), default: false)) {
            Writer::warn('Nothing was removed.');

            return 0;
        }

        $result = SupervisorJobs::remove($job);
        Writer::info(sprintf('The job [%s] was removed.', $job));
        $reportSupervisorResult($result);

        return 0;
    })->descriptions('Remove a Supervisor job and stop its processes', [
        'job'   => 'The job to remove',
        '--yes' => 'Do not ask for confirmation',
    ]);

    /**
     * Start, stop or restart Supervisor jobs.
     */
    foreach (['start' => 'Start', 'stop' => 'Stop', 'restart' => 'Restart'] as $action => $verb) {
        $app->command("supervisor:$action [job] [--site=] [--all]", function (
            ?string $job,
            ?string $site,
            bool $all
        ) use ($action, $supervisorEnabled, $supervisorTargets) {
            if (!$supervisorEnabled()) {
                return 1;
            }

            $names = $supervisorTargets($job, $site, $all);
            if ($names === null) {
                return 1;
            }

            if (!Supervisor::isRunning()) {
                Writer::error('The Supervisor daemon is not running. Start it with `valet start supervisor`.');

                return 1;
            }

            if ($action !== 'stop') {
                // Pick up changes made outside Valet (e.g. a .valetphprc); `update` already restarts the changed jobs.
                $result = SupervisorJobs::apply();
                if ($action === 'restart') {
                    $names = array_values(array_diff($names, $result['changed']));
                }
            }

            $ctlOutput = $names === [] ? '' : Supervisor::ctl($action . ' ' . implode(' ', array_map(
                static fn (string $name): string => escapeshellarg($name . ':*'),
                $names
            )));

            foreach (preg_split('/\R/', trim($ctlOutput)) ?: [] as $line) {
                if (str_contains($line, ': ')) {
                    [$process, $outcome] = explode(': ', $line, 2);
                    Writer::twoColumnDetail($process, $outcome);
                }
            }

            return 0;
        })->descriptions("$verb Supervisor jobs (by default, the jobs of the current site)", [
            'job'    => 'The job to ' . $action,
            '--site' => 'The site whose jobs to ' . $action,
            '--all'  => ucfirst($action) . ' every job',
        ]);
    }

    /**
     * Status of the processes of the Supervisor jobs.
     */
    $app->command('supervisor:status [job] [--json]', function (
        ?string $job,
        bool $json,
        OutputInterface $output
    ) use ($supervisorEnabled) {
        if (!$supervisorEnabled()) {
            return 1;
        }

        if ($job !== null && SupervisorJobs::find($job) === null) {
            Writer::error(sprintf('The job [%s] does not exist.', $job));

            return 1;
        }

        $processes = Supervisor::processes();
        $active = $processes !== null;
        $processes = array_values(array_filter(
            $processes ?? [],
            static fn (array $process): bool => $job === null || $process['group'] === $job
        ));

        if ($json) {
            $output->writeln(
                json_encode(['active' => $active, 'processes' => $processes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                OutputInterface::OUTPUT_RAW
            );

            return 0;
        }

        if (!$active) {
            Writer::error('The Supervisor daemon is not running. Start it with `valet start supervisor`.');

            return 1;
        }

        Writer::table(['Job', 'Process', 'State', 'PID', 'Uptime'], array_map(static fn (array $process): array => [
            $process['group'],
            $process['name'],
            $process['state'],
            $process['pid'] ?? '-',
            $process['uptime'] ?? $process['description'],
        ], $processes));

        return 0;
    })->descriptions('Show the processes of the Supervisor jobs', [
        'job'    => 'Only the processes of the given job',
        '--json' => 'Output the processes as JSON',
    ]);

    /**
     * Show the log of a Supervisor job.
     */
    $app->command('supervisor:logs job [-f|--follow] [--lines=] [--clear]', function (
        string $job,
        bool $follow,
        ?string $lines,
        bool $clear
    ) use ($supervisorEnabled) {
        if (!$supervisorEnabled()) {
            return 1;
        }

        if (SupervisorJobs::find($job) === null) {
            Writer::error(sprintf('The job [%s] does not exist.', $job));

            return 1;
        }

        if ($clear) {
            SupervisorJobs::clearLog($job);
            Writer::info(sprintf('The log of the job [%s] was cleared.', $job));

            return 0;
        }

        $file = SupervisorJobs::logFile($job);
        if (!Filesystem::exists($file)) {
            Writer::warn(sprintf('The job [%s] has no log yet (%s).', $job, $file));

            return 0;
        }

        CommandLine::passthru(sprintf(
            'tail -n %d %s %s',
            $lines !== null && ctype_digit($lines) ? (int)$lines : 50,
            $follow ? '-F' : '',
            escapeshellarg($file)
        ));

        return 0;
    })->descriptions('Show the log of a Supervisor job (stdout and stderr)', [
        'job'      => 'The job whose log to show',
        '--follow' => 'Keep printing new lines',
        '--lines'  => 'Number of lines to show; defaults to 50',
        '--clear'  => 'Empty the log and delete its rotated backups instead of showing it',
    ]);

    /**
     * Render every Supervisor job again, with the current PATH of the user's shell.
     */
    $app->command('supervisor:rebuild', function () use ($supervisorEnabled, $reportSupervisorResult) {
        if (!$supervisorEnabled()) {
            return 1;
        }

        $result = SupervisorJobs::rebuild(Supervisor::captureUserPath());
        Writer::info(sprintf(
            'The Supervisor jobs were rendered again with the PATH of your shell (%d changed).',
            count($result['changed'])
        ));
        $reportSupervisorResult($result);

        return 0;
    })->descriptions('Render every Supervisor job again, e.g. after installing tools or changing the default Node version', []);

    /**
     * Open the current directory in the browser.
     */
    $app->command('open [domain]', function ($domain = null) {
        $url = sprintf(
            'http://%s.%s/',
            $domain ?: basename(getcwd()),
            Configuration::get('domain')
        );

        passthru('xdg-open ' . escapeshellarg($url));
    })->descriptions('Open the site for the current (or specified) directory in your browser');

    /**
     * Generate a publicly accessible URL for your project.
     */
    $app->command('share', function () {
        Writer::warn(
            'It looks like you are running `cli/valet.php` directly,
            please use the `valet` script in the project root instead.'
        );
    })->descriptions('Generate a publicly accessible URL for your project');

    /**
     * Echo the currently tunneled URL.
     */
    $app->command('fetch-share-url', function () {
        echo Ngrok::currentTunnelUrl();
    })->descriptions('Get the URL to the current Ngrok tunnel');

    /**
     * Set authentication token in Ngrok.
     */
    $app->command('ngrok-auth [authtoken]', function ($authtoken) {
        if (!$authtoken) {
            Writer::error('Please provide ngrok auth token');
            return;
        }

        Ngrok::setAuthToken($authtoken);

        Writer::info('Ngrok authentication token set.');
    })->descriptions('Set authentication token for ngrok');
}

/**
 * Load all Valet extensions.
 */
foreach (Valet::extensions() as $extension) {
    include_once $extension;
}

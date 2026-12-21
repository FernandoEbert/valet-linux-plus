<?php

declare(strict_types=1);

namespace Valet;

use DomainException;
use InvalidArgumentException;

/**
 * The Supervisor jobs: stored in jobs.json (the source of truth) and rendered into conf.d.
 *
 * @phpstan-import-type Process from Supervisor
 * @phpstan-type JobReport array{name: string, site: string|null, directory: string, command: string, php: string|null, php_resolved: string|null, numprocs: int, autostart: bool, autorestart: bool, extra: string, created_at: string|null, running: int, state: string, log: string, processes?: list<array{name: string, state: string, pid: int|null, uptime: string|null, description: string}>}
 */
class SupervisorJobs
{
    public const PHP_AUTO = 'auto';

    public const MAX_NUMPROCS = 50;

    private const STORE_VERSION = 1;

    private const STOP_WAIT_SECONDS = 60;

    /**
     * Keys driven by the job fields, which the additional config cannot set. Jobs always run as the user.
     */
    private const RESERVED_KEYS = ['command', 'directory', 'numprocs', 'process_name', 'autostart', 'autorestart', 'user'];

    /**
     * Valet's php helper, which must not be taken for the real binary.
     */
    private const PHP_HELPER = '/usr/local/bin/php';

    /**
     * @var array<string, string|null> PHP binary by version, for one run
     */
    private array $phpBinaries = [];

    public function __construct(
        private Supervisor $supervisor,
        private Filesystem $files,
        private Configuration $config,
        private Site $site,
        private SiteIsolate $siteIsolate,
        private PhpFpm $phpFpm,
        private DevTools $devTools
    ) {
    }

    /**
     * Every job, keyed and sorted by name.
     * @return array<string, SupervisorJob>
     * @throws DomainException
     */
    public function all(): array
    {
        $jobs = [];
        foreach ($this->read()['jobs'] as $name => $data) {
            if (\is_array($data)) {
                $jobs[(string)$name] = SupervisorJob::fromArray((string)$name, $data);
            }
        }
        ksort($jobs);

        return $jobs;
    }

    public function find(string $name): ?SupervisorJob
    {
        return $this->all()[$name] ?? null;
    }

    /**
     * The PATH captured from the user's shell, given to every job.
     */
    public function userPath(): ?string
    {
        return $this->read()['path'];
    }

    /**
     * Validate a new job, store it and apply it.
     * @return array{changed: list<string>, errors: array<string, string>}
     * @throws InvalidArgumentException
     */
    public function create(SupervisorJob $job): array
    {
        $jobs = $this->all();
        if (isset($jobs[$job->name])) {
            throw new InvalidArgumentException(\sprintf('The job [%s] already exists.', $job->name));
        }

        $this->validate($job);
        $jobs[$job->name] = $job;
        $this->write($this->userPath(), $jobs);

        return $this->apply();
    }

    /**
     * Validate the new version of an existing job, store it and apply it.
     * @return array{changed: list<string>, errors: array<string, string>}
     * @throws InvalidArgumentException
     */
    public function update(SupervisorJob $job): array
    {
        $jobs = $this->all();
        if (!isset($jobs[$job->name])) {
            throw new InvalidArgumentException(\sprintf('The job [%s] does not exist.', $job->name));
        }

        $this->validate($job);
        $jobs[$job->name] = $job;
        $this->write($this->userPath(), $jobs);

        return $this->apply();
    }

    /**
     * Remove a job; applying the change stops its processes.
     * @return array{changed: list<string>, errors: array<string, string>}
     * @throws InvalidArgumentException
     */
    public function remove(string $name): array
    {
        $jobs = $this->all();
        if (!isset($jobs[$name])) {
            throw new InvalidArgumentException(\sprintf('The job [%s] does not exist.', $name));
        }

        unset($jobs[$name]);
        $this->write($this->userPath(), $jobs);

        return $this->apply();
    }

    /**
     * Store a newly captured PATH (when given) and render every job again.
     * @return array{changed: list<string>, errors: array<string, string>}
     */
    public function rebuild(?string $path = null): array
    {
        $this->write($path ?? $this->userPath(), $this->all());

        return $this->apply();
    }

    /**
     * Render every job into conf.d, writing only the files whose content changed, remove the files of
     * deleted jobs and, when the daemon runs, load the changes: `update` restarts only the jobs whose
     * config changed. A job that cannot be rendered keeps its previous file, so one broken job (e.g. its
     * PHP version was removed) never blocks the others: an invalid file would fail `reread` for all.
     * @return array{changed: list<string>, errors: array<string, string>}
     */
    public function apply(): array
    {
        $directory = $this->supervisor->path('conf.d');
        $this->files->ensureDirExists($directory, user());

        $changed = [];
        $errors = [];
        $expected = [];

        // Names only made of digits become integer keys, so the name is taken from the job itself.
        foreach ($this->all() as $job) {
            $file = $directory . '/' . $job->name . '.conf';
            $expected[] = $job->name . '.conf';

            try {
                $contents = $this->render($job);
            } catch (InvalidArgumentException $exception) {
                $errors[$job->name] = $exception->getMessage();

                continue;
            }

            if (!$this->files->exists($file) || $this->files->get($file) !== $contents) {
                $this->files->putAtomicAsUser($file, $contents);
                $changed[] = $job->name;
            }
        }

        foreach ($this->files->scandir($directory) as $file) {
            if (str_ends_with($file, '.conf') && !\in_array($file, $expected, true)) {
                $this->files->unlink($directory . '/' . $file);
                $changed[] = substr($file, 0, -\strlen('.conf'));
            }
        }

        if ($changed !== [] && $this->supervisor->isRunning()) {
            $this->supervisor->ctl('reread');
            $this->supervisor->ctl('update');
        }

        return ['changed' => $changed, 'errors' => $errors];
    }

    /**
     * Check a job without storing it; throws with a message for the user.
     * @throws InvalidArgumentException
     */
    public function validate(SupervisorJob $job): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $job->name) !== 1) {
            throw new InvalidArgumentException(\sprintf(
                'Invalid job name [%s]: use up to 64 letters, numbers, underscores and dashes.',
                $job->name
            ));
        }

        if (!str_starts_with($job->directory, '/') || !$this->files->isDir($job->directory)) {
            throw new InvalidArgumentException(\sprintf('The directory [%s] does not exist.', $job->directory));
        }

        if (trim($job->command) === '' || preg_match('/[\r\n\0]/', $job->command) === 1) {
            throw new InvalidArgumentException('The command must be a single, non-empty line.');
        }

        if ($job->php !== null && $job->php !== self::PHP_AUTO && $this->phpFpm->normalizePhpVersion($job->php) !== $job->php) {
            throw new InvalidArgumentException(\sprintf(
                'Invalid PHP option [%s]: use auto, a version such as 8.3, or none.',
                $job->php
            ));
        }

        if ($job->numprocs < 1 || $job->numprocs > self::MAX_NUMPROCS) {
            throw new InvalidArgumentException(\sprintf('The number of processes must be between 1 and %d.', self::MAX_NUMPROCS));
        }

        // Also checks the additional config and that the PHP binary exists.
        $this->render($job);
    }

    /**
     * The config file of a job.
     * @throws InvalidArgumentException
     */
    public function render(SupervisorJob $job): string
    {
        $extra = $this->parseExtra($job->extra);
        $environment = $this->environment($extra['environment']);

        $lines = [
            '; Managed by Valet Linux+ (valet supervisor:*). Changes here are overwritten.',
            '[program:' . $job->name . ']',
            'command=' . $this->escape($this->command($job)),
            'directory=' . $this->escape($job->directory),
            'process_name=%(program_name)s_%(process_num)02d',
            'numprocs=' . $job->numprocs,
            'autostart=' . ($job->autostart ? 'true' : 'false'),
            'autorestart=' . ($job->autorestart ? 'true' : 'false'),
            'redirect_stderr=true',
            'stdout_logfile=' . $this->escape($this->logFile($job->name)),
            'stdout_logfile_maxbytes=10MB',
            'stdout_logfile_backups=2',
            // Long enough for a queued job to finish, short enough not to hold `valet stop`.
            'stopwaitsecs=' . self::STOP_WAIT_SECONDS,
            // Signal the whole process group, so children (npm, node, shells) are not left behind.
            'stopasgroup=true',
            'killasgroup=true',
        ];

        if ($environment !== null) {
            $lines[] = 'environment=' . $environment;
        }

        // Appended after the generated keys: Supervisor keeps the last value of a repeated key.
        return implode("\n", [...$lines, ...$extra['lines']]) . "\n";
    }

    /**
     * Validate a job and return its config without storing it (`--dry-run`).
     * @throws InvalidArgumentException
     */
    public function preview(SupervisorJob $job): string
    {
        $this->validate($job);

        return $this->render($job);
    }

    /**
     * A free name for a job: the site (or folder) and a short form of the command, e.g. `shop-queue-work`.
     */
    public function suggestName(string $directory, string $command): string
    {
        $prefix = $this->site->nameContainingDirectory($directory) ?? basename($directory);
        $base = $this->slug($prefix . '-' . $this->commandSlug($command));
        $base = substr($base !== '' ? $base : 'job', 0, 60);

        $jobs = $this->all();
        $name = $base;
        for ($suffix = 2; isset($jobs[$name]); $suffix++) {
            $name = $base . '-' . $suffix;
        }

        return $name;
    }

    /**
     * The PHP version that replaces the leading `php` of the command, null when the command is left as is.
     */
    public function phpVersion(SupervisorJob $job): ?string
    {
        if ($job->php === null || preg_match('/^php(\s|$)/', ltrim($job->command)) !== 1) {
            return null;
        }

        return $job->php === self::PHP_AUTO ? $this->projectPhpVersion($job->directory) : $job->php;
    }

    /**
     * The PHP version of the project in a directory: the version its site is isolated with, then its
     * .valetphprc, then Valet's global version.
     */
    public function projectPhpVersion(string $directory): string
    {
        $root = $directory;
        $site = $this->site->nameContainingDirectory($directory);

        if ($site !== null) {
            $isolated = $this->siteIsolate->isolatedPhpVersion($this->config->parseDomain($site));
            $version = $isolated !== null ? $this->phpFpm->normalizePhpVersion($isolated) : '';
            if ($version !== '') {
                return $version;
            }

            $root = $this->site->sitePath($site) ?? $directory;
        }

        $phpRc = $root . '/.valetphprc';
        if ($this->files->exists($phpRc)) {
            $version = $this->phpFpm->normalizePhpVersion(trim($this->files->get($phpRc)));
            if ($version !== '') {
                return $version;
            }
        }

        return $this->phpFpm->getCurrentVersion();
    }

    /**
     * Names of the jobs that run in a directory or below it.
     * @return list<string>
     */
    public function inside(string $path): array
    {
        $path = rtrim($path, '/');

        return array_values(array_map(
            static fn (SupervisorJob $job): string => $job->name,
            array_filter(
                $this->all(),
                static fn (SupervisorJob $job): bool => $job->directory === $path || str_starts_with($job->directory, $path . '/')
            )
        ));
    }

    /**
     * The jobs with their status, for `valet supervisor` and `valet state --json`.
     * @return array{active: bool, jobs: list<JobReport>}
     */
    public function report(bool $withProcesses = false): array
    {
        $processes = $this->supervisor->processes();

        return [
            'active' => $processes !== null,
            'jobs'   => array_values(array_map(
                fn (SupervisorJob $job): array => $this->describe($job, $processes, $withProcesses),
                $this->all()
            )),
        ];
    }

    public function logFile(string $name): string
    {
        return $this->supervisor->logPath('supervisor-' . $name . '.log');
    }

    /**
     * Empty the log of a job and delete its rotated backups (`.log.1`, `.log.2`…).
     *
     * The log is truncated in place rather than removed: every process of the job writes to the
     * same file, opened by supervisord in append mode, so they keep logging from the start of it.
     * `supervisorctl clear` would remove and reopen it once per process, leaving the other
     * processes writing to a deleted file.
     */
    public function clearLog(string $name): void
    {
        $file = $this->logFile($name);
        if ($this->files->exists($file)) {
            $this->files->put($file, '');
        }

        foreach (glob($file . '.[0-9]*') ?: [] as $backup) {
            $this->files->unlink($backup);
        }
    }

    /**
     * @param list<Process>|null $processes
     * @return JobReport
     */
    private function describe(SupervisorJob $job, ?array $processes, bool $withProcesses): array
    {
        $own = array_values(array_filter(
            $processes ?? [],
            static fn (array $process): bool => $process['group'] === $job->name
        ));

        try {
            $php = $this->phpVersion($job);
        } catch (\Throwable) {
            $php = null;
        }

        $report = [
            'name'         => $job->name,
            'site'         => $this->site->nameContainingDirectory($job->directory),
            'directory'    => $job->directory,
            'command'      => $job->command,
            'php'          => $job->php,
            'php_resolved' => $php,
            'numprocs'     => $job->numprocs,
            'autostart'    => $job->autostart,
            'autorestart'  => $job->autorestart,
            'extra'        => $job->extra,
            'created_at'   => $job->createdAt,
            'running'      => \count(array_filter($own, static fn (array $process): bool => $process['state'] === 'RUNNING')),
            'state'        => $this->state($own, $processes === null),
            'log'          => basename($this->logFile($job->name)),
        ];

        if ($withProcesses) {
            $report['processes'] = array_map(static fn (array $process): array => [
                'name'        => $process['name'],
                'state'       => $process['state'],
                'pid'         => $process['pid'],
                'uptime'      => $process['uptime'],
                'description' => $process['description'],
            ], $own);
        }

        return $report;
    }

    /**
     * One state for the processes of a job: RUNNING (all), PARTIAL (some), else the most relevant one.
     * @param list<Process> $processes
     */
    private function state(array $processes, bool $unreachable): string
    {
        if ($unreachable || $processes === []) {
            return 'UNKNOWN';
        }

        $states = array_column($processes, 'state');
        $running = \count(array_keys($states, 'RUNNING', true));

        if ($running === \count($states)) {
            return 'RUNNING';
        }

        if ($running > 0) {
            return 'PARTIAL';
        }

        foreach (['FATAL', 'BACKOFF', 'STARTING', 'STOPPING'] as $state) {
            if (\in_array($state, $states, true)) {
                return $state;
            }
        }

        return 'STOPPED';
    }

    /**
     * The command with its leading `php` replaced by the absolute binary of the job's PHP version.
     * The versioned binary (php8.3) is used even for the global version, so `valet use` changes the
     * rendered file and `update` restarts the job.
     * @throws InvalidArgumentException
     */
    private function command(SupervisorJob $job): string
    {
        $version = $this->phpVersion($job);
        if ($version === null) {
            return $job->command;
        }

        $binary = $this->phpBinary($version);
        if ($binary === null) {
            throw new InvalidArgumentException(\sprintf('PHP %s is not installed: no php%s binary was found.', $version, $version));
        }

        return (string)preg_replace('/^php(?=\s|$)/', $binary, ltrim($job->command), 1);
    }

    private function phpBinary(string $version): ?string
    {
        if (!\array_key_exists($version, $this->phpBinaries)) {
            $binary = $this->devTools->getBin('php' . $version, [self::PHP_HELPER]);

            // Distributions without versioned binaries (e.g. Arch) only have `php`, for the global version.
            if ($binary === false && $version === $this->phpFpm->getCurrentVersion()) {
                $binary = $this->phpFpm->getPhpExecutablePath();
            }

            $this->phpBinaries[$version] = \is_string($binary) && $binary !== '' ? $binary : null;
        }

        return $this->phpBinaries[$version];
    }

    /**
     * The environment line: the user's PATH, merged with the `environment` of the additional config
     * (a second `environment` line would replace the first one instead of adding to it).
     */
    private function environment(?string $custom): ?string
    {
        $path = $this->userPath();
        $pathPair = $path !== null ? 'PATH="' . $this->escape(str_replace('"', '\"', $path)) . '"' : null;

        if ($custom === null || trim($custom) === '') {
            return $pathPair;
        }

        if ($pathPair === null || preg_match('/(^|,)\s*PATH\s*=/', $custom) === 1) {
            return $custom;
        }

        return $pathPair . ',' . $custom;
    }

    /**
     * Split the additional config into `key=value` lines and its `environment` value.
     * @return array{environment: string|null, lines: list<string>}
     * @throws InvalidArgumentException
     */
    private function parseExtra(string $extra): array
    {
        $environment = null;
        $lines = [];

        foreach (preg_split('/\R/', $extra) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, ';') || str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/^(?<key>[A-Za-z_][A-Za-z0-9_]*)\s*=\s*(?<value>.*)$/', $line, $match) !== 1) {
                throw new InvalidArgumentException(\sprintf('Invalid line in the additional config: [%s]. Use key=value lines.', $line));
            }

            $key = strtolower($match['key']);
            if (\in_array($key, self::RESERVED_KEYS, true)) {
                throw new InvalidArgumentException($key === 'user'
                    ? 'The additional config cannot set [user]: jobs always run as your user.'
                    : \sprintf('The additional config cannot set [%s]; use the job options instead.', $key));
            }

            // Supervisor expands %(name)s; any other `%` must be written as `%%`, or the whole config fails to load.
            if (preg_match('/%(?!\([A-Za-z_][A-Za-z0-9_]*\)[sd])/', str_replace('%%', '', $match['value'])) === 1) {
                throw new InvalidArgumentException(\sprintf('Write %% as %%%% in the additional config: [%s].', $line));
            }

            if ($key === 'environment') {
                $environment = $match['value'];

                continue;
            }

            $lines[] = $match['key'] . '=' . $match['value'];
        }

        return ['environment' => $environment, 'lines' => $lines];
    }

    /**
     * A short name for a command: the artisan command, the package script or the first words.
     */
    private function commandSlug(string $command): string
    {
        $words = array_values(array_filter(
            preg_split('/\s+/', trim($command)) ?: [],
            static fn (string $word): bool => $word !== '' && !str_starts_with($word, '-')
        ));

        if ($words !== [] && preg_match('/^php[\d.]*$/', basename($words[0])) === 1) {
            array_shift($words);
        }

        if ($words !== [] && basename($words[0]) === 'artisan') {
            return $this->slug($words[1] ?? 'artisan');
        }

        if (\count($words) >= 3 && \in_array(basename($words[0]), ['npm', 'yarn', 'pnpm', 'bun'], true) && $words[1] === 'run') {
            return $this->slug(basename($words[0]) . '-' . $words[2]);
        }

        return $this->slug(implode('-', array_map(
            static fn (string $word): string => pathinfo(basename($word), PATHINFO_FILENAME),
            \array_slice($words, 0, 2)
        )));
    }

    private function slug(string $value): string
    {
        return trim((string)preg_replace('/[^a-z0-9_]+/', '-', strtolower($value)), '-');
    }

    /**
     * Supervisor expands `%(name)s` in its config values; a literal `%` is written as `%%`.
     */
    private function escape(string $value): string
    {
        return str_replace('%', '%%', $value);
    }

    /**
     * @return array{path: string|null, jobs: array<mixed>}
     * @throws DomainException
     */
    private function read(): array
    {
        $file = $this->supervisor->path('jobs.json');
        if (!$this->files->exists($file)) {
            return ['path' => null, 'jobs' => []];
        }

        $data = json_decode($this->files->get($file), true);
        if (!\is_array($data)) {
            throw new DomainException(\sprintf('The Supervisor jobs file [%s] is empty or contains invalid JSON.', $file));
        }

        return [
            'path' => \is_string($data['path'] ?? null) && $data['path'] !== '' ? $data['path'] : null,
            'jobs' => \is_array($data['jobs'] ?? null) ? $data['jobs'] : [],
        ];
    }

    /**
     * @param array<string, SupervisorJob> $jobs
     */
    private function write(?string $path, array $jobs): void
    {
        ksort($jobs);
        $this->files->ensureDirExists($this->supervisor->path(), user());

        $this->files->putAtomicAsUser($this->supervisor->path('jobs.json'), json_encode([
            'version' => self::STORE_VERSION,
            'path'    => $path,
            'jobs'    => (object)array_map(static fn (SupervisorJob $job): array => $job->toArray(), $jobs),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL);
    }
}

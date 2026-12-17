<?php

declare(strict_types=1);

namespace Valet;

use ConsoleComponents\Writer;
use DomainException;
use Valet\Contracts\PackageManager;
use Valet\Contracts\ServiceManager;
use Valet\Facades\DevTools as DevToolsFacade;
use Valet\Facades\SupervisorJobs as SupervisorJobsFacade;
use Valet\PackageManagers\Dnf;
use Valet\PackageManagers\Yum;

/**
 * Valet's own supervisord, running as the user through the `valet-supervisor` service. Only the binaries
 * of the distribution package are used: its own service and config are left alone.
 *
 * @phpstan-type Process array{group: string, name: string, state: string, pid: int|null, uptime: string|null, description: string}
 */
class Supervisor
{
    public const SERVICE_NAME = 'valet-supervisor';

    public const PACKAGE = 'supervisor';

    /**
     * PATH systemd gives to services, the base of the fallback when the user's PATH cannot be read.
     */
    public const SYSTEM_PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin';

    /**
     * Unix socket paths are limited to 108 bytes (sun_path); keep a margin.
     */
    private const SOCKET_PATH_LIMIT = 100;

    private const SYSTEMD_UNIT = '/etc/systemd/system/' . self::SERVICE_NAME . '.service';

    private const INIT_SCRIPT = '/etc/init.d/' . self::SERVICE_NAME;

    private const PATH_MARKER = '__VALET_PATH__';

    private const PATH_TIMEOUT = 10;

    private const STATES = 'STOPPED|STARTING|RUNNING|BACKOFF|STOPPING|EXITED|FATAL|UNKNOWN';

    public function __construct(
        private PackageManager $pm,
        private ServiceManager $sm,
        private CommandLine $cli,
        private Filesystem $files
    ) {
    }

    /**
     * Valet's Supervisor directory, or a file inside it.
     */
    public function path(string $file = ''): string
    {
        return VALET_HOME_PATH . '/Supervisor' . ($file !== '' ? '/' . $file : '');
    }

    /**
     * Valet's log directory, or a file inside it.
     */
    public function logPath(string $file = ''): string
    {
        return VALET_HOME_PATH . '/Log' . ($file !== '' ? '/' . $file : '');
    }

    public function configPath(): string
    {
        return $this->path('supervisord.conf');
    }

    public function socketPath(): string
    {
        return $this->path('supervisor.sock');
    }

    /**
     * Whether the distribution packages Supervisor (installed or installable).
     */
    public function isAvailable(): bool
    {
        return $this->pm->available(self::PACKAGE);
    }

    /**
     * Why Supervisor is not available, when there is something the user can do about it.
     */
    public function unavailableReason(): ?string
    {
        // RHEL and its rebuilds (Rocky, Alma, CentOS) only ship Supervisor in EPEL; Fedora has it in its own repositories.
        if (($this->pm instanceof Dnf || $this->pm instanceof Yum) && !$this->files->exists('/etc/fedora-release')) {
            return 'Supervisor comes from the EPEL repository on this distribution. Enable it with '
                . '`sudo dnf install epel-release` and run `valet install` again.';
        }

        return null;
    }

    /**
     * Whether Valet's Supervisor service is installed.
     */
    public function isInstalled(): bool
    {
        return $this->files->exists(self::SYSTEMD_UNIT) || $this->files->exists(self::INIT_SCRIPT);
    }

    /**
     * Install the package, write the daemon config, the jobs and the service, then (re)start it.
     * @throws DomainException
     */
    public function install(): void
    {
        if (\strlen($this->socketPath()) > self::SOCKET_PATH_LIMIT) {
            throw new DomainException(\sprintf(
                'The Supervisor socket path [%s] is longer than %d characters, the limit of Unix sockets.',
                $this->socketPath(),
                self::SOCKET_PATH_LIMIT
            ));
        }

        $this->pm->ensureInstalled(self::PACKAGE);

        $this->files->ensureDirExists($this->path(), user());
        $this->files->ensureDirExists($this->path('conf.d'), user());
        $this->files->ensureDirExists($this->logPath(), user());

        $this->writeConfig();
        SupervisorJobsFacade::rebuild($this->captureUserPath());
        $this->writeService();

        $this->sm->enable(self::SERVICE_NAME);
        // A restart also picks up a changed daemon config or service when Valet is installed again.
        $this->sm->restart(self::SERVICE_NAME);
    }

    /**
     * Stop and remove the service. The jobs stay in ~/.config/valet/Supervisor.
     */
    public function uninstall(): void
    {
        if (!$this->isInstalled()) {
            return;
        }

        $this->sm->stop(self::SERVICE_NAME);
        $this->sm->disable(self::SERVICE_NAME);
        foreach ([self::SYSTEMD_UNIT, self::INIT_SCRIPT] as $file) {
            $this->files->remove($file);
        }

        if ($this->sm->isSystemd()) {
            $this->cli->quietly('systemctl daemon-reload');
        }
    }

    public function start(): void
    {
        if ($this->isInstalled()) {
            $this->sm->start(self::SERVICE_NAME);
        }
    }

    public function restart(): void
    {
        if ($this->isInstalled()) {
            $this->sm->restart(self::SERVICE_NAME);
        }
    }

    public function stop(): void
    {
        if ($this->isInstalled()) {
            $this->sm->stop(self::SERVICE_NAME);
        }
    }

    /**
     * Whether the daemon answers on its socket.
     */
    public function isRunning(): bool
    {
        return $this->processes() !== null;
    }

    /**
     * Run supervisorctl against Valet's daemon and return its standard output. The exit code is not an
     * error: `status` exits with 3 when any process is not running.
     */
    public function ctl(string $arguments): string
    {
        return $this->cli->run(\sprintf(
            'PYTHONWARNINGS=ignore supervisorctl -c %s %s 2>/dev/null',
            escapeshellarg($this->configPath()),
            $arguments
        ));
    }

    /**
     * Processes of every job, null when the daemon cannot be reached.
     * @return list<Process>|null
     */
    public function processes(): ?array
    {
        if (!$this->files->exists($this->socketPath())) {
            return null;
        }

        $output = $this->ctl('status');
        $processes = $this->parseStatus($output);

        // An unreachable or stopping daemon prints an error (`no such file`, `SHUTDOWN_STATE`) instead of processes.
        return $processes === [] && trim($output) !== '' ? null : $processes;
    }

    /**
     * Parse the output of `supervisorctl status`; lines that are not processes are skipped.
     * @return list<Process>
     */
    public function parseStatus(string $output): array
    {
        $processes = [];

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^(?<process>\S+)\s+(?<state>' . self::STATES . ')\b\s*(?<description>.*)$/', trim($line), $match) !== 1) {
                continue;
            }

            [$group, $name] = str_contains($match['process'], ':')
                ? explode(':', $match['process'], 2)
                : [$match['process'], $match['process']];
            $running = preg_match('/^pid (?<pid>\d+), uptime (?<uptime>.+)$/', $match['description'], $details) === 1;

            $processes[] = [
                'group'       => $group,
                'name'        => $name,
                'state'       => $match['state'],
                'pid'         => $running ? (int)$details['pid'] : null,
                'uptime'      => $running ? $details['uptime'] : null,
                'description' => trim($match['description']),
            ];
        }

        return $processes;
    }

    /**
     * The PATH of the user's login shell, which the jobs need to find tools like npm (nvm) or Composer
     * packages. systemd starts the daemon with a minimal PATH.
     */
    public function captureUserPath(): string
    {
        $shell = $this->userShell();
        $probe = basename($shell) === 'fish'
            ? \sprintf("printf '%s%%s%s' (string join : \$PATH)", self::PATH_MARKER, self::PATH_MARKER)
            : \sprintf("printf '%s%%s%s' \"\$PATH\"", self::PATH_MARKER, self::PATH_MARKER);

        // Login + interactive, so .profile and .bashrc (where nvm usually starts) are loaded. A clean environment
        // makes the result depend only on the user's shell files, not on who runs it (valet install through sudo,
        // a terminal, the desktop app); otherwise a rebuild would restart jobs over a different inherited PATH.
        $command = \sprintf(
            'env -i HOME=%s USER=%s LOGNAME=%s SHELL=%s PATH=%s %s -l -i -c %s',
            escapeshellarg($this->userHome()),
            escapeshellarg(user()),
            escapeshellarg(user()),
            escapeshellarg($shell),
            escapeshellarg(self::SYSTEM_PATH),
            escapeshellarg($shell),
            escapeshellarg($probe)
        );

        if (isset($_SERVER['SUDO_USER'])) {
            $command = \sprintf('sudo -u %s -H %s', escapeshellarg(user()), $command);
        }

        // --foreground keeps sudo in our process group: in a background group, sudo's use_pty stops it with
        // SIGTTOU. -k escalates to SIGKILL, since interactive shells ignore SIGTERM.
        $output = $this->cli->run(\sprintf(
            'timeout --foreground -k 2 %d %s < /dev/null 2>/dev/null',
            self::PATH_TIMEOUT,
            $command
        ));

        $path = $this->parseCapturedPath($output);
        if ($path !== null) {
            return $path;
        }

        Writer::warn('Could not read the PATH of your shell; Supervisor jobs will use a default PATH.');

        return $this->fallbackPath();
    }

    /**
     * The PATH printed between the markers, without empty or repeated entries.
     */
    public function parseCapturedPath(string $output): ?string
    {
        $marker = preg_quote(self::PATH_MARKER, '/');
        if (preg_match('/' . $marker . '(.*?)' . $marker . '/s', $output, $match) !== 1) {
            return null;
        }

        $entries = array_values(array_unique(array_filter(
            explode(':', trim($match[1])),
            static fn (string $entry): bool => $entry !== ''
        )));

        return $entries === [] ? null : implode(':', $entries);
    }

    private function fallbackPath(): string
    {
        $home = $this->userHome();

        return implode(':', [$home . '/.local/bin', self::SYSTEM_PATH, $home . '/.config/composer/vendor/bin']);
    }

    private function userShell(): string
    {
        $entry = explode(':', trim($this->cli->run('getent passwd ' . escapeshellarg(user()))));
        $shell = $entry[6] ?? '';

        return $shell !== '' && $this->files->exists($shell) ? $shell : '/bin/bash';
    }

    private function userHome(): string
    {
        return \dirname(VALET_HOME_PATH, 2);
    }

    private function writeConfig(): void
    {
        $this->files->putAsUser($this->configPath(), strArrayReplace([
            'VALET_SUPERVISOR_PATH' => $this->escapeIni($this->path()),
            'VALET_LOG_PATH'        => $this->escapeIni($this->logPath()),
        ], $this->files->get(VALET_ROOT_PATH . '/cli/stubs/supervisor/supervisord.conf')));
    }

    private function writeService(): void
    {
        $replacements = [
            'VALET_SUPERVISOR_PATH' => $this->path(),
            'VALET_USER_HOME'       => $this->userHome(),
            'VALET_USER'            => user(),
            'VALET_GROUP'           => (string)group(),
            'SUPERVISORD_BIN'       => DevToolsFacade::getBin('supervisord') ?: '/usr/bin/supervisord',
        ];

        if ($this->sm->isSystemd()) {
            // `%` starts a systemd specifier.
            $replacements = array_map(static fn (string $value): string => str_replace('%', '%%', $value), $replacements);

            $this->files->put(
                self::SYSTEMD_UNIT,
                strArrayReplace($replacements, $this->files->get(VALET_ROOT_PATH . '/cli/stubs/init/valet-supervisor'))
            );
            $this->cli->quietly('systemctl daemon-reload');

            return;
        }

        $this->files->put(
            self::INIT_SCRIPT,
            strArrayReplace($replacements, $this->files->get(VALET_ROOT_PATH . '/cli/stubs/init/valet-supervisor.sh'))
        );
        $this->cli->run('chmod +x ' . self::INIT_SCRIPT);
    }

    /**
     * Supervisor expands `%(name)s` in its config values; a literal `%` is written as `%%`.
     */
    private function escapeIni(string $value): string
    {
        return str_replace('%', '%%', $value);
    }
}

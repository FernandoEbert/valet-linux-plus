<?php

namespace Valet\Tests\Unit;

use ConsoleComponents\Writer;
use Mockery;
use Mockery\MockInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Valet\CommandLine;
use Valet\Contracts\PackageManager;
use Valet\Contracts\ServiceManager;
use Valet\Filesystem;
use Valet\PackageManagers\Apt;
use Valet\PackageManagers\Dnf;
use Valet\Supervisor;
use Valet\Tests\TestCase;

use function Valet\user;

class SupervisorTest extends TestCase
{
    private PackageManager|MockInterface $pm;
    private ServiceManager|MockInterface $sm;
    private CommandLine|MockInterface $cli;
    private Filesystem|MockInterface $files;
    private Supervisor $supervisor;
    private ?string $sudoUser;

    public function setUp(): void
    {
        // Tests run as the current user, without sudo; the value is restored, or removed, in tearDown().
        $this->sudoUser = isset($_SERVER['SUDO_USER']) && \is_string($_SERVER['SUDO_USER']) ? $_SERVER['SUDO_USER'] : null;
        unset($_SERVER['SUDO_USER']);

        parent::setUp();

        $this->pm = Mockery::mock(PackageManager::class);
        $this->sm = Mockery::mock(ServiceManager::class);
        $this->cli = Mockery::mock(CommandLine::class);
        $this->files = Mockery::mock(Filesystem::class);
        $this->supervisor = new Supervisor($this->pm, $this->sm, $this->cli, $this->files);
    }

    public function tearDown(): void
    {
        // Leaving a fake SUDO_USER behind would make user() return it, and the next tests chown files to it.
        if ($this->sudoUser === null) {
            unset($_SERVER['SUDO_USER']);
        } else {
            $_SERVER['SUDO_USER'] = $this->sudoUser;
        }

        parent::tearDown();
    }

    /**
     * @test
     */
    public function itWillParseTheStatusOfSupervisorctl(): void
    {
        // Output captured from supervisorctl 4.2.5.
        $output = <<<'OUT'
            fatal:fatal_00                   FATAL     Exited too quickly (process log may have details)
            five:five_00                     RUNNING   pid 308883, uptime 0:00:25
            five:five_02                     STOPPED   Dec 17 08:24 AM
            horizon:horizon_00               RUNNING   pid 680634, uptime 3 days, 13:34:47
            npmok                            EXITED    Dec 17 08:26 AM
            notfound:notfound_00             FATAL     can't find command 'npm'
            OUT;

        $processes = $this->supervisor->parseStatus($output);

        $this->assertCount(6, $processes);
        $this->assertSame(
            ['group' => 'five', 'name' => 'five_00', 'state' => 'RUNNING', 'pid' => 308883, 'uptime' => '0:00:25', 'description' => 'pid 308883, uptime 0:00:25'],
            $processes[1]
        );
        $this->assertSame('3 days, 13:34:47', $processes[3]['uptime']);
        $this->assertSame(['group' => 'five', 'name' => 'five_02', 'state' => 'STOPPED', 'pid' => null, 'uptime' => null, 'description' => 'Dec 17 08:24 AM'], $processes[2]);
        $this->assertSame(['npmok', 'npmok', 'EXITED'], [$processes[4]['group'], $processes[4]['name'], $processes[4]['state']]);
        $this->assertSame("can't find command 'npm'", $processes[5]['description']);
    }

    /**
     * @test
     */
    public function itWillNotReachADaemonWithoutSocket(): void
    {
        $this->files->shouldReceive('exists')->with(VALET_HOME_PATH . '/Supervisor/supervisor.sock')->andReturnFalse();
        $this->cli->shouldNotReceive('run');

        $this->assertNull($this->supervisor->processes());
        $this->assertFalse($this->supervisor->isRunning());
    }

    public static function unreachableOutputProvider(): array
    {
        return [
            'stale socket' => ['unix:///home/user/.config/valet/Supervisor/supervisor.sock refused connection'],
            'shutting down' => ["error: <class 'xmlrpc.client.Fault'>, <Fault 6: 'SHUTDOWN_STATE'>: file: client.py line: 668"],
        ];
    }

    /**
     * @test
     * @dataProvider unreachableOutputProvider
     */
    public function itWillNotReachADaemonThatAnswersWithAnError(string $output): void
    {
        $this->files->shouldReceive('exists')->andReturnTrue();
        $this->cli->shouldReceive('run')->once()->andReturn($output);

        $this->assertNull($this->supervisor->processes());
    }

    /**
     * @test
     */
    public function itWillReachARunningDaemonWithoutJobs(): void
    {
        $this->files->shouldReceive('exists')->andReturnTrue();
        $this->cli->shouldReceive('run')
            ->once()
            ->with("PYTHONWARNINGS=ignore supervisorctl -c '" . VALET_HOME_PATH . "/Supervisor/supervisord.conf' status 2>/dev/null")
            ->andReturn('');

        $this->assertSame([], $this->supervisor->processes());
    }

    /**
     * @test
     */
    public function itWillParseTheCapturedPath(): void
    {
        $output = "Welcome back!\n__VALET_PATH__/home/u/.local/bin:/usr/bin::/home/u/.nvm/versions/node/v22.16.0/bin:/usr/bin__VALET_PATH__";

        $this->assertSame(
            '/home/u/.local/bin:/usr/bin:/home/u/.nvm/versions/node/v22.16.0/bin',
            $this->supervisor->parseCapturedPath($output)
        );
        $this->assertNull($this->supervisor->parseCapturedPath('bash: no job control in this shell'));
        $this->assertNull($this->supervisor->parseCapturedPath('__VALET_PATH____VALET_PATH__'));
    }

    /**
     * @test
     */
    public function itWillCaptureThePathFromTheLoginShellOfTheUser(): void
    {
        $this->cli->shouldReceive('run')->once()->with("getent passwd '" . user() . "'")->andReturn("u:x:1000:1000::/home/u:/usr/bin/zsh\n");
        $this->files->shouldReceive('exists')->with('/usr/bin/zsh')->andReturnTrue();
        $this->cli->shouldReceive('run')->once()->andReturnUsing(function (string $command): string {
            $this->assertStringStartsWith('timeout --foreground -k 2 10 env -i ', $command);
            $this->assertStringContainsString("SHELL='/usr/bin/zsh' PATH='" . Supervisor::SYSTEM_PATH . "' '/usr/bin/zsh' -l -i -c ", $command);
            $this->assertStringContainsString('"$PATH"', $command);
            $this->assertStringNotContainsString('sudo', $command);
            $this->assertStringEndsWith('< /dev/null 2>/dev/null', $command);

            return '__VALET_PATH__/home/u/.nvm/versions/node/v22.16.0/bin:/usr/bin__VALET_PATH__';
        });

        $this->assertSame('/home/u/.nvm/versions/node/v22.16.0/bin:/usr/bin', $this->supervisor->captureUserPath());
    }

    /**
     * @test
     */
    public function itWillCaptureThePathAsTheUserWhenRunningWithSudo(): void
    {
        $_SERVER['SUDO_USER'] = 'valet-ci-user';

        $this->cli->shouldReceive('run')->once()->with("getent passwd 'valet-ci-user'")->andReturn('valet-ci-user:x:1001:1001::/home/valet-ci-user:/usr/bin/fish');
        $this->files->shouldReceive('exists')->with('/usr/bin/fish')->andReturnTrue();
        $this->cli->shouldReceive('run')->once()->andReturnUsing(function (string $command): string {
            $this->assertStringContainsString("timeout --foreground -k 2 10 sudo -u 'valet-ci-user' -H env -i ", $command);
            $this->assertStringContainsString("USER='valet-ci-user' LOGNAME='valet-ci-user' SHELL='/usr/bin/fish'", $command);
            $this->assertStringContainsString("'/usr/bin/fish' -l -i -c ", $command);
            $this->assertStringContainsString('(string join : $PATH)', $command);

            return '__VALET_PATH__/usr/bin__VALET_PATH__';
        });

        $this->assertSame('/usr/bin', $this->supervisor->captureUserPath());
    }

    /**
     * @test
     */
    public function itWillFallBackToADefaultPathWhenTheShellPrintsNothing(): void
    {
        Writer::fake();
        $this->cli->shouldReceive('run')->with("getent passwd '" . user() . "'")->andReturn('');
        $this->cli->shouldReceive('run')->andReturnUsing(function (string $command): string {
            $this->assertStringContainsString("'/bin/bash' -l -i -c ", $command);

            return '';
        });

        $path = $this->supervisor->captureUserPath();

        $this->assertStringContainsString(Supervisor::SYSTEM_PATH, $path);
        $this->assertStringEndsWith('/.config/composer/vendor/bin', $path);

        /** @var BufferedOutput $output */
        $output = Writer::output();
        $this->assertStringContainsString('Could not read the PATH of your shell', $output->fetch());
    }

    /**
     * @test
     */
    public function itWillPointToEpelOnRhelRebuilds(): void
    {
        $dnf = Mockery::mock(Dnf::class);
        $this->files->shouldReceive('exists')->with('/etc/fedora-release')->andReturn(false, true);
        $supervisor = new Supervisor($dnf, $this->sm, $this->cli, $this->files);

        $this->assertStringContainsString('sudo dnf install epel-release', (string)$supervisor->unavailableReason());
        $this->assertNull($supervisor->unavailableReason());

        $apt = new Supervisor(Mockery::mock(Apt::class), $this->sm, $this->cli, $this->files);
        $this->assertNull($apt->unavailableReason());
    }

    /**
     * @test
     */
    public function itWillCheckThatTheDistributionPackagesSupervisor(): void
    {
        $this->pm->shouldReceive('available')->once()->with('supervisor')->andReturnFalse();

        $this->assertFalse($this->supervisor->isAvailable());
    }

    /**
     * @test
     */
    public function itWillUninstallTheService(): void
    {
        $this->files->shouldReceive('exists')->with('/etc/systemd/system/valet-supervisor.service')->andReturnTrue();
        $this->sm->shouldReceive('stop')->once()->with('valet-supervisor');
        $this->sm->shouldReceive('disable')->once()->with('valet-supervisor');
        $this->files->shouldReceive('remove')->once()->with('/etc/systemd/system/valet-supervisor.service');
        $this->files->shouldReceive('remove')->once()->with('/etc/init.d/valet-supervisor');
        $this->sm->shouldReceive('isSystemd')->andReturnTrue();
        $this->cli->shouldReceive('quietly')->once()->with('systemctl daemon-reload');

        $this->supervisor->uninstall();
    }

    /**
     * @test
     */
    public function itWillLeaveServicesAloneWhenSupervisorIsNotInstalled(): void
    {
        $this->files->shouldReceive('exists')->andReturnFalse();
        $this->sm->shouldNotReceive('stop');
        $this->sm->shouldNotReceive('restart');
        $this->sm->shouldNotReceive('disable');

        $this->supervisor->uninstall();
        $this->supervisor->restart();
        $this->supervisor->stop();
        $this->assertFalse($this->supervisor->isInstalled());
    }
}

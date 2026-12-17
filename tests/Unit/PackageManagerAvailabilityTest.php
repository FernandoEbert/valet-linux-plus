<?php

namespace Valet\Tests\Unit;

use Mockery;
use Mockery\MockInterface;
use Valet\CommandLine;
use Valet\Contracts\PackageManager;
use Valet\Contracts\ServiceManager;
use Valet\PackageManagers\Apt;
use Valet\PackageManagers\Dnf;
use Valet\PackageManagers\Eopkg;
use Valet\PackageManagers\PackageKit;
use Valet\PackageManagers\Pacman;
use Valet\PackageManagers\Yum;
use Valet\Tests\TestCase;

class PackageManagerAvailabilityTest extends TestCase
{
    private CommandLine|MockInterface $cli;

    public function setUp(): void
    {
        parent::setUp();

        $this->cli = Mockery::mock(CommandLine::class);
    }

    /**
     * Package manager, a fragment of the repository query and whether it answers by exit code (else by output).
     */
    public static function packageManagerProvider(): array
    {
        return [
            'apt'        => [Apt::class, "apt-cache madison 'supervisor'", false],
            'dnf'        => [Dnf::class, "dnf -q list --available 'supervisor'", true],
            'yum'        => [Yum::class, "yum -q list available 'supervisor'", true],
            'pacman'     => [Pacman::class, "pacman -Si 'supervisor'", true],
            'eopkg'      => [Eopkg::class, 'eopkg list-available', true],
            'packagekit' => [PackageKit::class, "pkcon resolve 'supervisor'", true],
        ];
    }

    /**
     * @test
     * @dataProvider packageManagerProvider
     * @param class-string<PackageManager> $class
     */
    public function itWillFindAPackageInTheRepositories(string $class, string $query, bool $byExitCode): void
    {
        $this->expectQuery($query, found: true, byExitCode: $byExitCode);

        $this->assertTrue($this->packageManager($class)->available('supervisor'));
    }

    /**
     * @test
     * @dataProvider packageManagerProvider
     * @param class-string<PackageManager> $class
     */
    public function itWillReportAPackageMissingFromTheRepositories(string $class, string $query, bool $byExitCode): void
    {
        $this->expectQuery($query, found: false, byExitCode: $byExitCode);

        $this->assertFalse($this->packageManager($class)->available('supervisor'));
    }

    /**
     * @test
     */
    public function itWillTreatAnInstalledPackageAsAvailable(): void
    {
        $this->cli->shouldReceive('run')->once()->andReturn('supervisor');

        $this->assertTrue($this->packageManager(Apt::class)->available('supervisor'));
    }

    /**
     * @param class-string<PackageManager> $class
     */
    private function packageManager(string $class): PackageManager
    {
        return new $class($this->cli, Mockery::mock(ServiceManager::class));
    }

    /**
     * The installed-package check finds nothing, then the repository query answers.
     */
    private function expectQuery(string $query, bool $found, bool $byExitCode): void
    {
        $calls = 0;

        $this->cli->shouldReceive('run')->twice()->andReturnUsing(
            function (string $command, ?callable $onError = null) use (&$calls, $query, $found, $byExitCode): string {
                if (++$calls === 1) {
                    return '';
                }

                $this->assertStringContainsString($query, $command);

                if ($byExitCode) {
                    if (!$found && $onError !== null) {
                        $onError(1, '');
                    }

                    return '';
                }

                return $found ? "supervisor | 4.2.5-1 | http://archive.ubuntu.com/ubuntu noble/universe amd64 Packages\n" : '';
            }
        );
    }
}

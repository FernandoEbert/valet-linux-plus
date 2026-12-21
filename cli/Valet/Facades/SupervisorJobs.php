<?php

namespace Valet\Facades;

use Valet\SupervisorJob;

/**
 * Class SupervisorJobs.
 *
 * @phpstan-import-type JobReport from \Valet\SupervisorJobs
 *
 * @method static array<string, SupervisorJob> all()
 * @method static SupervisorJob|null find(string $name)
 * @method static string|null userPath()
 * @method static array{changed: list<string>, errors: array<string, string>} create(SupervisorJob $job)
 * @method static array{changed: list<string>, errors: array<string, string>} update(SupervisorJob $job)
 * @method static array{changed: list<string>, errors: array<string, string>} remove(string $name)
 * @method static array{changed: list<string>, errors: array<string, string>} rebuild(?string $path = null)
 * @method static array{changed: list<string>, errors: array<string, string>} apply()
 * @method static void        validate(SupervisorJob $job)
 * @method static string      render(SupervisorJob $job)
 * @method static string      preview(SupervisorJob $job)
 * @method static string      suggestName(string $directory, string $command)
 * @method static string|null phpVersion(SupervisorJob $job)
 * @method static string      projectPhpVersion(string $directory)
 * @method static list<string> inside(string $path)
 * @method static array{active: bool, jobs: list<JobReport>} report(bool $withProcesses = false)
 * @method static string      logFile(string $name)
 * @method static void        clearLog(string $name)
 */
class SupervisorJobs extends Facade
{
}

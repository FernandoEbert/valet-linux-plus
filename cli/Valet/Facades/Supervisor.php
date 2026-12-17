<?php

namespace Valet\Facades;

/**
 * Class Supervisor.
 *
 * @phpstan-import-type Process from \Valet\Supervisor
 *
 * @method static string           path(string $file = '')
 * @method static string           logPath(string $file = '')
 * @method static string           configPath()
 * @method static string           socketPath()
 * @method static bool             isAvailable()
 * @method static string|null      unavailableReason()
 * @method static bool             isInstalled()
 * @method static void             install()
 * @method static void             uninstall()
 * @method static void             start()
 * @method static void             restart()
 * @method static void             stop()
 * @method static bool             isRunning()
 * @method static string           ctl(string $arguments)
 * @method static list<Process>|null processes()
 * @method static string           captureUserPath()
 */
class Supervisor extends Facade
{
}

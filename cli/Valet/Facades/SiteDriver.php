<?php

namespace Valet\Facades;

/**
 * Class SiteDriver.
 *
 * @method static array<int, array{id: string, name: string, custom: bool}> available()
 * @method static string|null find(string $driver)
 * @method static string      name(string $driver)
 * @method static string      label(string $driver)
 * @method static string|null pinned(string $site)
 * @method static void        pin(string $site, string $driver)
 * @method static void        unpin(string $site)
 * @method static string|null detected(string $sitePath, string $siteName)
 * @method static string|null effective(string $site, string $sitePath)
 * @method static bool        isAvailable(string $driver)
 * @method static string      siteName(string $site)
 */
class SiteDriver extends Facade
{
}

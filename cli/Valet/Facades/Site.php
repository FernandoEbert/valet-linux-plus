<?php

namespace Valet\Facades;

/**
 * Class Site.
 *
 * @method static void        pruneLinks()
 * @method static string      getSiteUrl(string $directory)
 * @method static string|null phpRcVersion($site)
 * @method static string|null sitePath(string $site)
 * @method static string|null nameForDirectory(string $directory)
 * @method static string|null nameContainingDirectory(string $directory)
 * @method static \Illuminate\Support\Collection<int|string, string> servedSites()
 */
class Site extends Facade
{
}

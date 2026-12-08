<?php

namespace Valet\Facades;

/**
 * Class Releases.
 *
 * @method static array<int, string>    all()
 * @method static array<string, string> latestPerMinor(array $versions)
 * @method static array<string, string> upgradesFrom(string $current, array $versions)
 * @method static array<string, string> upgradeOptions(string $current, array $versions)
 * @method static string|null           resolve(string $requested, array $versions)
 */
class Releases extends Facade
{
}

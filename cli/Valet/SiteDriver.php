<?php

declare(strict_types=1);

namespace Valet;

use Valet\Drivers\ValetDriver;

/**
 * Per-site driver pinning.
 *
 * Valet detects the driver of a site on every request. `valet driver` pins one instead: it is stored in
 * config.json by site name and server.php uses it before falling back to the detection.
 *
 * Drivers are identified the same way ValetDriver::assign() queues them: "LaravelValetDriver",
 * "Specific\WordPressValetDriver" or "Custom\SampleValetDriver".
 */
class SiteDriver
{
    public const CONFIG_KEY = 'site_drivers';

    /**
     * The driver a project ships in its root. It always comes first in the detection, so it cannot be pinned.
     */
    public const LOCAL = 'LocalValetDriver';

    private const SHIPPED = ['LaravelValetDriver', 'BasicWithPublicValetDriver', 'BasicValetDriver'];
    private const CUSTOM_PREFIX = 'Custom\\';
    private const SUFFIX = 'ValetDriver';

    /**
     * @var array<int, array{id: string, name: string, custom: bool}>|null
     */
    private ?array $catalog = null;

    public function __construct(private Configuration $config, private Filesystem $files)
    {
    }

    /**
     * Drivers a site can be pinned to, sorted by name.
     * @return array<int, array{id: string, name: string, custom: bool}>
     */
    public function available(): array
    {
        if ($this->catalog !== null) {
            return $this->catalog;
        }

        // Specific drivers are loaded first, custom ones may extend them
        $specific = ValetDriver::specificDrivers();
        $ids = array_unique(array_merge($this->customDrivers(), self::SHIPPED, $specific));

        $catalog = [];
        foreach ($ids as $id) {
            if (!is_subclass_of('Valet\Drivers\\' . $id, ValetDriver::class)) {
                continue;
            }

            $catalog[] = ['id' => $id, 'name' => $this->name($id), 'custom' => $this->isCustom($id)];
        }

        usort($catalog, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $this->catalog = $catalog;
    }

    /**
     * Find a driver by its identifier or by its short name ("wordpress", "WordPressValetDriver").
     * Custom drivers win over the shipped ones, like in the detection.
     */
    public function find(string $driver): ?string
    {
        $needle = strtolower(trim($driver));
        $match = null;

        foreach ($this->available() as $candidate) {
            $id = $candidate['id'];

            if (strtolower($id) === $needle) {
                return $id;
            }

            $class = strtolower($this->className($id));
            $short = strtolower($candidate['name']);

            if (($needle === $class || $needle === $short) && ($match === null || $candidate['custom'])) {
                $match = $id;
            }
        }

        return $match;
    }

    /**
     * Short name of a driver: "WordPress" for "Specific\WordPressValetDriver".
     */
    public function name(string $driver): string
    {
        $class = $this->className($driver);

        return str_ends_with($class, self::SUFFIX) && $class !== self::SUFFIX
            ? substr($class, 0, -\strlen(self::SUFFIX))
            : $class;
    }

    /**
     * Name of a driver to show to the user.
     */
    public function label(string $driver): string
    {
        $name = $this->name($driver);

        return match (true) {
            $driver === self::LOCAL  => $name . ' (LocalValetDriver.php)',
            $this->isCustom($driver) => $name . ' (custom)',
            default                  => $name,
        };
    }

    /**
     * Driver pinned to the site, even when it no longer exists.
     */
    public function pinned(string $site): ?string
    {
        $driver = $this->pins()[$this->siteName($site)] ?? null;

        return \is_string($driver) && $driver !== '' ? $driver : null;
    }

    public function pin(string $site, string $driver): void
    {
        $pins = $this->pins();
        $pins[$this->siteName($site)] = $driver;

        $this->config->set(self::CONFIG_KEY, $pins);
    }

    public function unpin(string $site): void
    {
        $pins = $this->pins();
        $site = $this->siteName($site);

        if (!\array_key_exists($site, $pins)) {
            return;
        }

        unset($pins[$site]);

        // An empty map is written as "{}", an empty PHP array would become a JSON list
        $this->config->set(self::CONFIG_KEY, $pins === [] ? new \stdClass() : $pins);
    }

    /**
     * Driver the detection picks for the project.
     *
     * A LocalValetDriver.php is reported without being loaded: it holds project code and its class
     * name is the same in every project, so two of them cannot live in the same process.
     */
    public function detected(string $sitePath, string $siteName): ?string
    {
        if ($this->files->exists($sitePath . '/' . self::LOCAL . '.php')) {
            return self::LOCAL;
        }

        try {
            $driver = ValetDriver::assign($sitePath, $this->siteName($siteName), '/');
        } catch (\Throwable) {
            return null;
        }

        return $driver === null ? null : substr($driver::class, \strlen('Valet\Drivers\\'));
    }

    /**
     * Driver that serves the site: the pinned one while it exists, the detected one otherwise.
     */
    public function effective(string $site, string $sitePath): ?string
    {
        $pinned = $this->pinned($site);

        if ($pinned !== null && $this->isAvailable($pinned)) {
            return $pinned;
        }

        return $this->detected($sitePath, $site);
    }

    public function isAvailable(string $driver): bool
    {
        return \in_array($driver, array_column($this->available(), 'id'), true);
    }

    /**
     * Site name without TLD, so the pin survives `valet domain`.
     */
    public function siteName(string $site): string
    {
        $tld = $this->config->get('domain');

        if (!\is_string($tld) || $tld === '') {
            return $site;
        }

        return (string)preg_replace('/\.' . preg_quote($tld, '/') . '$/', '', $site);
    }

    /**
     * @return array<string, mixed>
     */
    private function pins(): array
    {
        $pins = $this->config->get(self::CONFIG_KEY, []);

        return \is_array($pins) ? $pins : [];
    }

    /**
     * A broken driver in "~/.config/valet/Drivers" must not take the whole catalog down.
     * @return array<int, string>
     */
    private function customDrivers(): array
    {
        try {
            return ValetDriver::customDrivers();
        } catch (\Throwable) {
            return [];
        }
    }

    private function isCustom(string $driver): bool
    {
        return str_starts_with($driver, self::CUSTOM_PREFIX);
    }

    private function className(string $driver): string
    {
        $position = strrpos($driver, '\\');

        return $position === false ? $driver : substr($driver, $position + 1);
    }
}

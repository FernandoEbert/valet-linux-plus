<?php

namespace Valet;

use Illuminate\Support\Collection;
use Valet\Facades\PhpFpm as PhpFpmFacade;
use Valet\Traits\Paths;

class Site
{
    use Paths;

    public Configuration $config;
    public CommandLine $cli;
    public Filesystem $files;

    /**
     * Create a new Site instance.
     */
    public function __construct(Configuration $config, CommandLine $cli, Filesystem $files)
    {
        $this->config = $config;
        $this->cli = $cli;
        $this->files = $files;
    }

    /**
     * Remove all broken symbolic links.
     */
    public function pruneLinks(): void
    {
        $this->files->ensureDirExists($this->sitesPath(), user());

        $this->files->removeBrokenLinksAt($this->sitesPath());
    }

    /**
     * Get the site URL from a directory if it's a valid Valet site.
     * @throws \DomainException
     */
    public function getSiteUrl(string $directory): string
    {
        $tld = $this->config->get('domain');

        if ($directory == '.' || $directory == './') { // Allow user to use dot as current directory site `--site=.`
            $directory = basename((string)getcwd());
        }

        $directory = str_replace('.' . $tld, '', $directory); // Remove .tld from site name if it was provided

        $servedSites = $this->servedSites();
        if (!$servedSites->has($directory)) {
            throw new \DomainException("The [{$directory}] site could not be found in Valet's site list.");
        }

        return $directory . '.' . $tld;
    }

    /**
     * Get PHP version from .valetphprc for a site.
     */
    public function phpRcVersion(string $site): ?string
    {
        $servedSites = $this->servedSites();
        if ($servedSites->has($site)) {
            $sitePath = $servedSites->get($site);
            $path = $sitePath . '/.valetphprc';

            if ($this->files->exists($path)) {
                return PhpFpmFacade::normalizePhpVersion(trim($this->files->get($path)));
            }
        }
        return null;
    }

    /**
     * Get the project directory of a served site (with or without TLD).
     */
    public function sitePath(string $site): ?string
    {
        /** @var string $tld */
        $tld = $this->config->get('domain');
        $site = (string)preg_replace('/\.' . preg_quote($tld, '/') . '$/', '', $site);

        $path = $this->servedSites()->get($site);

        return \is_string($path) ? $path : null;
    }

    /**
     * Get the name of the site served from a directory, null when Valet does not serve it.
     * It differs from the folder name when the directory is linked under another name.
     */
    public function nameForDirectory(string $directory): ?string
    {
        $directory = $this->files->realpath($directory);
        $servedSites = $this->servedSites();
        $folder = basename($directory);

        $served = $servedSites->get($folder);
        if (\is_string($served) && $this->files->realpath($served) === $directory) {
            return $folder;
        }

        foreach ($servedSites as $name => $path) {
            if ($this->files->realpath($path) === $directory) {
                return (string)$name;
            }
        }

        return null;
    }

    /**
     * Get the name of the site that contains a directory (the site itself or any folder inside it),
     * null when the directory is outside every served site. The deepest site wins.
     */
    public function nameContainingDirectory(string $directory): ?string
    {
        $directory = rtrim($this->files->realpath($directory) ?: $directory, '/');
        $match = null;
        $matchLength = -1;

        foreach ($this->servedSites() as $name => $path) {
            $path = rtrim($this->files->realpath($path) ?: $path, '/');

            if (($directory === $path || str_starts_with($directory, $path . '/')) && \strlen($path) > $matchLength) {
                $match = (string)$name;
                $matchLength = \strlen($path);
            }
        }

        return $match;
    }

    /**
     * List of all sites served by valet (parked and linked), keyed by site name.
     * @return Collection<int|string, string>
     */
    public function servedSites(): Collection
    {
        $parkedSites = [];

        /** @var array<int, string> $parkedPaths */
        $parkedPaths = $this->config->get('paths', []);
        foreach ($parkedPaths as $path) {
            if ($path === $this->sitesPath()) {
                continue;
            }

            $sites = $this->files->scandir($path);
            foreach ($sites as $site) {
                if ($this->files->isDir($path . '/' . $site)) {
                    $parkedSites[$site] = $path . '/' . $site;
                }
            }
        }

        // Get sites from links
        $linkedSites = $this->files->scandir($this->sitesPath());
        foreach ($linkedSites as $linkedSite) {
            $parkedSites[$linkedSite] = $this->files->realpath($this->sitesPath($linkedSite));
        }

        return collect($parkedSites);
    }
}

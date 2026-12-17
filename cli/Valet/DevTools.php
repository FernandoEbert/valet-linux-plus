<?php

namespace Valet;

use ConsoleComponents\Writer;
use DomainException;
use Valet\Contracts\PackageManager;
use Valet\Contracts\ServiceManager;

class DevTools
{
    /**
     * Sublime binary selector.\
     */
    public const VS_CODE = 'code';

    /**
     * Sublime binary selector.
     */
    public const SUBLIME = 'subl';

    /**
     * PHPStorm binary selector.
     */
    public const PHP_STORM = 'phpstorm.sh';

    /**
     * Atom binary selector.
     */
    public const ATOM = 'atom';

    public PackageManager $pm;
    public ServiceManager $sm;
    public CommandLine $cli;
    public Filesystem $files;

    /**
     * Create a new DevTools instance.
     */
    public function __construct(PackageManager $pm, ServiceManager $sm, CommandLine $cli, Filesystem $files)
    {
        $this->cli = $cli;
        $this->pm = $pm;
        $this->sm = $sm;
        $this->files = $files;
    }

    /**
     * First executable of the service that is not ignored: every match on the PATH, then `locate`.
     * Checking every PATH match keeps a wrapper found first (Valet's `/usr/local/bin/php` helper)
     * from hiding the real binary behind it when `locate` is not installed.
     * @param string[] $ignoredServices
     */
    public function getBin(string $service, array $ignoredServices = []): false|string
    {
        return $this->firstAllowed($this->getService($service), $ignoredServices)
            ?? $this->firstAllowed($this->getServiceByLocate("bin/$service"), $ignoredServices)
            ?? false;
    }

    /**
     * First path listed in a command output that is not ignored.
     * @param string[] $ignoredServices
     */
    private function firstAllowed(false|string $output, array $ignoredServices): ?string
    {
        if ($output === false) {
            return null;
        }

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $bin = trim((string)preg_replace('/\s\s+/', ' ', $line));

            if ($bin !== '' && !in_array($bin, $ignoredServices, true)) {
                return $bin;
            }
        }

        return null;
    }

    public function run(string $folder, string $service): void
    {
        if ($bin = $this->ensureInstalled($service)) {
            $this->runService($bin, $folder);
        } else {
            Writer::warn("$service not available");
        }
    }

    /**
     * @return false|string
     */
    private function ensureInstalled(string $service)
    {
        return $this->getBin($service);
    }

    /**
     * Every match of the service on the PATH, in PATH order.
     * @return false|string
     */
    private function getService(string $service)
    {
        try {
            return $this->cli->run(
                "which -a $service",
                function () {
                    throw new DomainException('Service not available');
                }
            );
        } catch (DomainException $e) {
            return false;
        }
    }

    /**
     * @return false|string
     */
    private function getServiceByLocate(string $service)
    {
        try {
            return $this->cli->run(
                "locate --regex $service$",
                function () {
                    throw new DomainException('Service not available');
                }
            );
        } catch (DomainException $e) {
            return false;
        }
    }

    private function runService(string $bin, ?string $folder = null): void
    {
        $this->cli->quietly("$bin $folder");
    }
}

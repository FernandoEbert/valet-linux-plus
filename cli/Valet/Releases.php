<?php

declare(strict_types=1);

namespace Valet;

use Throwable;
use Valet\Exceptions\VersionException;
use Valet\Facades\Request as RequestFacade;

/**
 * Published Valet Linux+ releases, as listed by GitHub.
 */
class Releases
{
    public const LATEST = 'latest';

    private const URL = 'https://api.github.com/repos/FernandoEbert/valet-linux-plus/releases?per_page=100';

    /**
     * Stable tags only: "2.4.0", "v2.4.0" or the legacy "1.5". The first group is the minor line.
     */
    private const VERSION_PATTERN = '/^v?((\d+\.\d+)(?:\.\d+)?)$/';

    /**
     * Every stable release, newest first.
     *
     * @return array<int, string>
     * @throws VersionException
     */
    public function all(): array
    {
        try {
            $response = RequestFacade::get(self::URL)->send();
        } catch (Throwable $e) {
            throw new VersionException('Could not reach GitHub to list the Valet Linux+ releases: ' . $e->getMessage(), 0, $e);
        }

        if ($response->hasErrors() || !is_array($response->body)) {
            throw new VersionException(\sprintf(
                'GitHub did not return the Valet Linux+ releases (HTTP %d). Try again in a few minutes.',
                $response->code
            ));
        }

        $versions = [];

        foreach ($response->body as $release) {
            if (!is_object($release) || !empty($release->draft) || !empty($release->prerelease)) {
                continue;
            }

            $version = $this->normalize($release->tag_name ?? null);

            if ($version !== null) {
                $versions[$version] = $version;
            }
        }

        if ($versions === []) {
            throw new VersionException('GitHub returned no published release of Valet Linux+.');
        }

        $versions = array_values($versions);
        usort($versions, static fn (string $a, string $b): int => version_compare($b, $a));

        return $versions;
    }

    /**
     * The highest patch of each minor line, newest first, keyed by "major.minor".
     *
     * @param array<int, string> $versions
     * @return array<string, string>
     */
    public function latestPerMinor(array $versions): array
    {
        usort($versions, static fn (string $a, string $b): int => version_compare($b, $a));

        $lines = [];

        foreach ($versions as $version) {
            $minor = $this->minorOf($version);

            if ($minor !== null && !isset($lines[$minor])) {
                $lines[$minor] = $version;
            }
        }

        return $lines;
    }

    /**
     * The minor lines that are newer than the given version.
     *
     * @param array<int, string> $versions
     * @return array<string, string>
     */
    public function upgradesFrom(string $current, array $versions): array
    {
        $current = $this->normalize($current) ?? $current;

        return array_filter(
            $this->latestPerMinor($versions),
            static fn (string $version): bool => version_compare($version, $current, '>')
        );
    }

    /**
     * Choices for the upgrade prompt: "latest" first, then one entry per older minor line that is
     * still newer than the given version. Empty when there is nothing to upgrade to.
     *
     * @param array<int, string> $versions
     * @return array<string, string>
     */
    public function upgradeOptions(string $current, array $versions): array
    {
        $upgrades = array_values($this->upgradesFrom($current, $versions));

        if ($upgrades === []) {
            return [];
        }

        $options = [self::LATEST => \sprintf('Latest (%s)', $upgrades[0])];

        foreach (\array_slice($upgrades, 1) as $version) {
            $options[$version] = $version;
        }

        return $options;
    }

    /**
     * Turn what the user asked for into a published version: "latest", a minor line ("2.3", which
     * means its highest patch) or an exact version ("2.3.0", "v2.3.0").
     *
     * @param array<int, string> $versions
     */
    public function resolve(string $requested, array $versions): ?string
    {
        $requested = strtolower(trim($requested));

        if ($requested === self::LATEST) {
            return array_values($this->latestPerMinor($versions))[0] ?? null;
        }

        $version = $this->normalize($requested);

        if ($version === null) {
            return null;
        }

        // Two segments name a minor line, even when a legacy tag ("1.5") has that exact name.
        if ($version === $this->minorOf($version)) {
            return $this->latestPerMinor($versions)[$version] ?? null;
        }

        return in_array($version, $versions, true) ? $version : null;
    }

    /**
     * Strip the optional "v" prefix; null when the tag is not a stable version.
     */
    private function normalize(mixed $tag): ?string
    {
        if (!is_string($tag) || preg_match(self::VERSION_PATTERN, trim($tag), $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    private function minorOf(string $version): ?string
    {
        return preg_match(self::VERSION_PATTERN, $version, $matches) === 1 ? $matches[2] : null;
    }
}

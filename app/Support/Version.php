<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Which build of the portal is running.
 *
 * The number in VERSION is set by hand when something is released; the commit
 * is read straight out of the checkout, because the server deploys by
 * resetting to a branch and that is the only thing that always tells the
 * truth about what is on disk.
 */
final class Version
{
    /** The released version, as written in the VERSION file. */
    public static function name(): string
    {
        $file = base_path('VERSION');

        return is_readable($file)
            ? trim((string) file_get_contents($file))
            : 'dev';
    }

    /** The short commit hash the checkout is on, when there is one. */
    public static function commit(): ?string
    {
        $sha = self::head();

        return $sha === null ? null : substr($sha, 0, 7);
    }

    /**
     * When this checkout last moved.
     *
     * The deploy resets the branch, so the file's timestamp is the moment
     * this code landed on this machine — which is the question being asked.
     */
    public static function deployedAt(): ?CarbonImmutable
    {
        $ref = self::refFile();

        if ($ref === null || ! is_readable($ref)) {
            return null;
        }

        $time = filemtime($ref);

        return $time === false ? null : CarbonImmutable::createFromTimestamp($time);
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        return [
            'name' => self::name(),
            'commit' => self::commit(),
            'deployed_at' => self::deployedAt()?->toIso8601String(),
        ];
    }

    private static function head(): ?string
    {
        $ref = self::refFile();

        if ($ref !== null && is_readable($ref)) {
            return trim((string) file_get_contents($ref));
        }

        // A packed checkout keeps no loose ref file; the HEAD itself may also
        // be detached, in which case it holds the hash directly.
        $head = base_path('.git/HEAD');

        if (! is_readable($head)) {
            return null;
        }

        $contents = trim((string) file_get_contents($head));

        return str_starts_with($contents, 'ref:') ? null : $contents;
    }

    private static function refFile(): ?string
    {
        $head = base_path('.git/HEAD');

        if (! is_readable($head)) {
            return null;
        }

        $contents = trim((string) file_get_contents($head));

        if (! str_starts_with($contents, 'ref:')) {
            return null;
        }

        return base_path('.git/'.trim(substr($contents, 4)));
    }
}

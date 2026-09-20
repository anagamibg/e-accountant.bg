<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Which of the portal's own dependencies have a newer release.
 *
 * Only the packages this application asks for by name are checked: the rest
 * are whatever those happen to need, and telling an accountant that a
 * transitive package is one patch behind is noise. Answers are cached, and
 * the two registries are asked in parallel because there are about sixty of
 * them and one request each way would take a minute.
 */
class DependencyReport
{
    private const CACHE_KEY = 'system.dependencies';

    private const LOCK_KEY = 'system.dependencies.refresh';

    private const LOCK_SECONDS = 120;

    private const PACKAGIST = 'https://repo.packagist.org/p2/';

    private const NPM = 'https://registry.npmjs.org/';

    /**
     * @return array<string, mixed>
     */
    public function get(bool $refresh = false): array
    {
        $cached = $this->cached();

        if (! $refresh && $cached !== null) {
            return $cached;
        }

        // Single-flight lock prevents concurrent refresh bursts from opening
        // multiple parallel 57-request HTTP waves on the shared VPS.
        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return $this->cached() ?? [
                'checked_at' => now()->toIso8601String(),
                'php' => [],
                'js' => [],
            ];
        }

        try {
            if (! $refresh) {
                $fresh = $this->cached();

                if ($fresh !== null) {
                    return $fresh;
                }
            }

            $report = $this->build();
            Cache::put(self::CACHE_KEY, $report, now()->addHours(6));

            return $report;
        } finally {
            $lock->release();
        }
    }

    /**
     * What the last check found, without starting a new one.
     *
     * @return array<string, mixed>|null
     */
    public function cached(): ?array
    {
        /** @var array<string, mixed>|null $cached */
        $cached = Cache::get(self::CACHE_KEY);

        return $cached;
    }

    /**
     * The check, written out as a briefing for whoever does the upgrade.
     *
     * Reading a table off a screen and typing the package names back in is
     * the part of this job nobody does carefully, so the screen hands over a
     * file instead: what is behind, which jumps are major, and the rules this
     * repository expects an upgrade to be done under.
     *
     * @param  array<string, mixed>  $report
     */
    public function prompt(array $report): string
    {
        $checked = isset($report['checked_at'])
            ? CarbonImmutable::parse((string) $report['checked_at'])->toDayDateTimeString()
            : 'just now';

        /** @var array<int, array<string, mixed>> $php */
        $php = array_values(array_filter((array) ($report['php'] ?? []), fn (array $row): bool => (bool) $row['outdated']));
        /** @var array<int, array<string, mixed>> $js */
        $js = array_values(array_filter((array) ($report['js'] ?? []), fn (array $row): bool => (bool) $row['outdated']));

        $lines = [
            '# Update the dependencies of '.config('app.name'),
            '',
            'Checked on '.$checked.' against repo.packagist.org and registry.npmjs.org.',
            '',
            'Laravel 13 + Inertia 3 + React 19 + Tailwind 4. Read `CLAUDE.md` first:',
            'it holds the rules this repository is written under.',
            '',
            '## How to go about it',
            '',
            '- Take one package, or one group that has to move together, at a time.',
            '- Run `composer test` (pint, phpstan level 7, the suite) after each group and',
            '  do not move on while it is red. For anything JavaScript also run',
            '  `npm run check` and `npm run build`.',
            '- A major jump is marked below. Read its upgrade guide before changing the',
            '  constraint, and say in the commit message what had to change because of it.',
            '- Plain commit messages, no attribution trailers.',
            '- Deploy only if asked: `./deploy.sh` runs the tests, builds and pushes.',
            '',
        ];

        $lines = array_merge($lines, $this->promptTable('PHP — composer.json', $php));
        $lines = array_merge($lines, $this->promptTable('JavaScript — package.json', $js));

        if ($php === [] && $js === []) {
            $lines[] = 'Nothing is behind. There is nothing to do.';
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, string>
     */
    private function promptTable(string $title, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $lines = [
            '## '.$title,
            '',
            '| Package | Installed | Latest | Note |',
            '| --- | --- | --- | --- |',
        ];

        foreach ($rows as $row) {
            $lines[] = sprintf(
                '| `%s` | %s | %s | %s |',
                $row['name'],
                $row['current'],
                $row['latest'],
                ($row['major'] ?? false) ? 'major — read the upgrade guide' : '',
            );
        }

        $lines[] = '';

        return $lines;
    }

    /** @return array<string, mixed> */
    protected function build(): array
    {
        $php = $this->check($this->composerPackages(), fn (Pool $pool, string $name) => $pool
            ->as($name)
            ->timeout(10)
            ->get(self::PACKAGIST.$name.'.json'), $this->latestFromPackagist(...));

        $js = $this->check($this->npmPackages(), fn (Pool $pool, string $name) => $pool
            ->as($name)
            ->timeout(10)
            ->get(self::NPM.$name.'/latest'), $this->latestFromNpm(...));

        return [
            'checked_at' => now()->toIso8601String(),
            'php' => $php,
            'js' => $js,
        ];
    }

    /**
     * @param  array<string, string>  $installed  package name => installed version
     * @param  callable(Pool, string): mixed  $request
     * @param  callable(Response, string): ?string  $read
     * @return array<int, array<string, mixed>>
     */
    private function check(array $installed, callable $request, callable $read): array
    {
        $rows = [];

        // In batches, so that a hundred sockets are never opened at once on a
        // box that is shared with other sites.
        foreach (array_chunk($installed, 12, true) as $chunk) {
            try {
                /** @var array<string, Response> $responses */
                $responses = Http::pool(fn (Pool $pool): array => array_map(
                    fn (string $name) => $request($pool, $name),
                    array_keys($chunk),
                ));
            } catch (Throwable) {
                $responses = [];
            }

            foreach ($chunk as $name => $current) {
                $response = $responses[$name] ?? null;
                $latest = $response instanceof Response && $response->successful()
                    ? $read($response, $name)
                    : null;

                $rows[] = [
                    'name' => $name,
                    'current' => $current,
                    'latest' => $latest,
                    'outdated' => $latest !== null && $this->isNewer($latest, $current),
                    'major' => $latest !== null && $this->isMajorJump($latest, $current),
                ];
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$b['outdated'], $a['name']] <=> [$a['outdated'], $b['name']]);

        return $rows;
    }

    /**
     * Direct PHP dependencies with the version composer.lock actually pinned.
     *
     * @return array<string, string>
     */
    private function composerPackages(): array
    {
        $json = $this->readJson(base_path('composer.json'));
        $lock = $this->readJson(base_path('composer.lock'));

        /** @var array<string, string> $required */
        $required = array_merge(
            (array) ($json['require'] ?? []),
            (array) ($json['require-dev'] ?? []),
        );

        $locked = [];

        foreach (array_merge((array) ($lock['packages'] ?? []), (array) ($lock['packages-dev'] ?? [])) as $package) {
            if (is_array($package) && isset($package['name'], $package['version'])) {
                $locked[(string) $package['name']] = ltrim((string) $package['version'], 'v');
            }
        }

        $packages = [];

        foreach (array_keys($required) as $name) {
            $name = (string) $name;

            // php itself and the extensions are the platform, not packages.
            if (! str_contains($name, '/')) {
                continue;
            }

            if (isset($locked[$name])) {
                $packages[$name] = $locked[$name];
            }
        }

        return $packages;
    }

    /**
     * @return array<string, string>
     */
    private function npmPackages(): array
    {
        $json = $this->readJson(base_path('package.json'));
        $lock = $this->readJson(base_path('package-lock.json'));

        /** @var array<string, string> $declared */
        $declared = array_merge(
            (array) ($json['dependencies'] ?? []),
            (array) ($json['devDependencies'] ?? []),
        );

        /** @var array<string, array<string, mixed>> $installed */
        $installed = (array) ($lock['packages'] ?? []);
        $packages = [];

        foreach (array_keys($declared) as $name) {
            $name = (string) $name;
            $entry = $installed['node_modules/'.$name] ?? null;

            $packages[$name] = is_array($entry) && isset($entry['version'])
                ? (string) $entry['version']
                : ltrim((string) $declared[$name], '^~');
        }

        return $packages;
    }

    /** @return array<string, mixed> */
    private function readJson(string $path): array
    {
        if (! is_readable($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function latestFromPackagist(Response $response, string $name): ?string
    {
        /** @var array<string, mixed> $body */
        $body = $response->json() ?? [];
        /** @var array<int, array<string, mixed>> $versions */
        $versions = (array) (($body['packages'] ?? [])[$name] ?? []);

        foreach ($versions as $version) {
            $number = ltrim((string) ($version['version'] ?? ''), 'v');

            // Packagist lists newest first; the first stable numeric semver wins.
            if ($number !== '' && $this->isStableVersion($number)) {
                return $number;
            }
        }

        return null;
    }

    private function latestFromNpm(Response $response, string $name): ?string
    {
        /** @var array<string, mixed> $body */
        $body = $response->json() ?? [];
        $version = ltrim((string) ($body['version'] ?? ''), 'v');

        if ($version === '' || ! $this->isStableVersion($version)) {
            return null;
        }

        return $version;
    }

    /**
     * Accept only bounded numeric stable semver strings (X.Y or X.Y.Z).
     * Rejecting prerelease tags (-canary/-rc) and +build metadata prevents
     * untrusted registry responses from injecting text into the upgrade prompt.
     */
    private function isStableVersion(string $version): bool
    {
        return preg_match('/^\d{1,5}\.\d{1,5}(?:\.\d{1,5})?$/', $version) === 1;
    }

    private function isNewer(string $latest, string $current): bool
    {
        return version_compare($latest, $current, '>');
    }

    /** A different first number means reading a changelog before upgrading. */
    private function isMajorJump(string $latest, string $current): bool
    {
        return $this->isNewer($latest, $current)
            && (int) strtok($latest, '.') > (int) strtok($current, '.');
    }
}

<?php

namespace Tests\Unit;

use App\Support\DashboardModules;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The two language files are read by both PHP and React, so they have to stay
 * in step with each other.
 */
class TranslationTest extends TestCase
{
    #[Test]
    public function both_languages_define_the_same_keys(): void
    {
        $english = $this->keys('en');
        $bulgarian = $this->keys('bg');

        $this->assertSame(
            [],
            array_values(array_diff($english, $bulgarian)),
            'These keys are missing from lang/bg.json.',
        );

        $this->assertSame(
            [],
            array_values(array_diff($bulgarian, $english)),
            'These keys are missing from lang/en.json.',
        );
    }

    /**
     * The blocks of the overview are declared in three places and all three
     * must agree: App\Support\DashboardModules says what to compute,
     * dashboard-modules.tsx lists what the library offers, and the chart
     * blocks are drawn in dashboard-charts.tsx. The keys are stored in saved
     * layouts, so a block that falls out of step is a screen somebody has
     * arranged and can no longer see.
     */
    #[Test]
    public function every_dashboard_block_is_declared_wherever_it_has_to_be(): void
    {
        $library = $this->frontendKeys(
            'dashboard-modules.tsx',
            "/^    (?:\.\.\.chart\\('([a-z_]+)'|([a-z_]+): (?:figure\\(|\\{))/m",
        );

        $this->assertSame(
            [],
            array_values(array_diff(DashboardModules::keys(), $library)),
            'These blocks are computed by the backend and offered by nothing.',
        );

        $charts = $this->frontendKeys(
            'dashboard-modules.tsx',
            "/^    \\.\\.\\.chart\\('([a-z_]+)'/m",
        );

        $this->assertNotSame([], $charts);
        $this->assertSame(
            [],
            array_values(array_diff(
                $charts,
                $this->frontendKeys('dashboard-charts.tsx', '/^    ([a-z_]+): \\(/m'),
            )),
            'These chart blocks are offered by the library and drawn by nothing.',
        );
    }

    /**
     * @return array<int, string>
     */
    private function frontendKeys(string $file, string $pattern): array
    {
        preg_match_all($pattern, (string) file_get_contents(resource_path('js/lib/'.$file)), $matches);

        $keys = array_merge(...array_slice($matches, 1));

        return array_values(array_unique(array_filter($keys)));
    }

    #[Test]
    public function placeholders_match_between_languages(): void
    {
        $english = $this->lines('en');
        $bulgarian = $this->lines('bg');

        foreach ($english as $key => $line) {
            $this->assertSame(
                $this->placeholders($line),
                $this->placeholders($bulgarian[$key] ?? ''),
                "The placeholders of [{$key}] differ between languages.",
            );
        }
    }

    #[Test]
    public function no_translation_is_left_empty(): void
    {
        foreach (['en', 'bg'] as $locale) {
            foreach ($this->lines($locale) as $key => $line) {
                $this->assertNotSame('', trim($line), "[{$key}] is empty in {$locale}.");
            }
        }
    }

    /**
     * A placeholder that is a prefix of another, such as :to and :total, needs
     * the longest match replaced first. The frontend sorts for that; this test
     * makes sure the situation is noticed if it spreads.
     */
    #[Test]
    public function overlapping_placeholders_are_replaced_correctly(): void
    {
        app()->setLocale('bg');

        $this->assertSame(
            'Показани 1–3 от 42',
            __('common.showing', ['from' => 1, 'to' => 3, 'total' => 42]),
        );
    }

    /**
     * @return array<int, string>
     */
    private function keys(string $locale): array
    {
        $keys = array_keys($this->lines($locale));
        sort($keys);

        return $keys;
    }

    /**
     * @return array<string, string>
     */
    private function lines(string $locale): array
    {
        return json_decode(
            (string) file_get_contents(base_path("lang/{$locale}.json")),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @return array<int, string>
     */
    private function placeholders(string $line): array
    {
        preg_match_all('/:([a-z_]+)/', $line, $matches);

        $found = array_unique($matches[1]);
        sort($found);

        return array_values($found);
    }
}

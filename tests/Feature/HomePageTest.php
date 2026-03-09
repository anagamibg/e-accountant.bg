<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The front door.
 *
 * A visitor gets the landing page, which exists to say what the portal is
 * and send them to the sign-in form. Everything behind it is private, and
 * search engines are told to stay away from all of it.
 */
class HomePageTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_visitor_gets_the_landing_page(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('home'));
    }

    /** Somebody who is already signed in has no use for it. */
    #[Test]
    public function a_signed_in_reader_goes_straight_to_their_own_area(): void
    {
        $this->actingAs(User::factory()->client()->create())
            ->get('/')
            ->assertRedirect(route('client.home'));

        $this->actingAs(User::factory()->accountant()->create())
            ->get('/')
            ->assertRedirect(route('accountant.companies.index'));
    }

    #[Test]
    public function every_response_asks_search_engines_not_to_index_the_site(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet')
            ->assertHeader('X-Frame-Options', 'DENY');
    }

    /**
     * Enforced, not reported: it shipped reporting first and reported
     * nothing, so the header name is now part of what has to hold.
     */
    #[Test]
    public function every_response_carries_an_enforced_content_policy(): void
    {
        $response = $this->get(route('login'))->assertOk();

        $response->assertHeaderMissing('Content-Security-Policy-Report-Only');

        $policy = (string) $response->headers->get('Content-Security-Policy');

        foreach ([
            "default-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "frame-ancestors 'none'",
            "form-action 'self'",
        ] as $directive) {
            $this->assertStringContainsString($directive, $policy);
        }

        // A nonce the page can quote, rather than 'unsafe-inline'. This is
        // the whole point: an injected <script> cannot guess it.
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[A-Za-z0-9]+'/", $policy);
        $this->assertStringNotContainsString("script-src 'self' 'unsafe-inline'", $policy);

        // And a different one every time, or it would not be a secret.
        $second = (string) $this->get(route('login'))
            ->headers->get('Content-Security-Policy');

        $this->assertNotSame($policy, $second);
    }

    /**
     * Vite serves from a port of its own while it is hot, and the hot-reload
     * client talks back over a socket. Neither exists in a deployment, and
     * neither may be permitted there.
     */
    #[Test]
    public function the_policy_lets_nothing_in_from_anywhere_else(): void
    {
        $policy = (string) $this->get(route('login'))
            ->headers->get('Content-Security-Policy');

        foreach (['ws:', 'ws://', 'http://', '*', "'unsafe-eval'"] as $loophole) {
            $this->assertStringNotContainsString($loophole, $policy);
        }
    }

    /** The two inline blocks in the layout quote that nonce. */
    #[Test]
    public function the_inline_blocks_in_the_layout_carry_the_nonce(): void
    {
        $response = $this->get(route('login'))->assertOk();

        preg_match(
            "/'nonce-([A-Za-z0-9]+)'/",
            (string) $response->headers->get('Content-Security-Policy'),
            $matches,
        );

        $nonce = $matches[1] ?? '';

        $this->assertNotSame('', $nonce);

        $html = (string) $response->getContent();

        // The two blocks the layout writes out itself; @vite puts the same
        // nonce on everything else it emits.
        $this->assertStringContainsString('<script nonce="'.$nonce.'">', $html);
        $this->assertStringContainsString('<style nonce="'.$nonce.'">', $html);
    }

    /**
     * One language reaches the browser, not both, and the layout names the
     * chunk so it is fetched alongside everything else rather than discovered
     * once the application is already running.
     */
    #[Test]
    public function the_layout_preloads_the_readers_language_and_only_theirs(): void
    {
        $html = (string) $this->get(route('login'))->assertOk()->getContent();

        preg_match_all('/<link rel="modulepreload" href="([^"]+)">/', $html, $matches);

        $this->assertCount(1, $matches[1], 'Exactly one language is preloaded.');
        $this->assertStringContainsString('/bg-', $matches[1][0]);
        $this->assertStringNotContainsString('/en-', $html);
    }

    /**
     * There is no resources/js/ssr.tsx and deploy.sh does not build one, so a
     * flag saying otherwise only told the next reader something untrue.
     */
    #[Test]
    public function server_side_rendering_is_not_claimed(): void
    {
        $this->assertFalse(config('inertia.ssr.enabled'));
        $this->assertFileDoesNotExist(resource_path('js/ssr.tsx'));
    }

    #[Test]
    public function robots_txt_disallows_everything(): void
    {
        $this->assertStringContainsString(
            'Disallow: /',
            (string) file_get_contents(public_path('robots.txt')),
        );
    }
}

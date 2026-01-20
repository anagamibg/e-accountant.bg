<?php

namespace App\Http\Middleware;

use App\Support\Impersonation;
use App\Support\Platform;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Resolves the active locale for the request.
 *
 * Priority: the signed-in user's own preference, then a session override from
 * the language switcher, then the portal's language.
 *
 * The browser's Accept-Language header is deliberately not consulted. This is
 * a Bulgarian firm's portal and the sign-in screen is the first thing anyone
 * sees; a browser set to English is usually just a browser, not a preference
 * about this portal, and the switcher is in the corner of every screen for
 * the people it is not.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $this->resolve($request);

        App::setLocale($locale);
        View::share('localeChunk', $this->chunkFor($locale));

        return $next($request);
    }

    /**
     * Where this language's strings live in the build.
     *
     * The frontend fetches one language rather than both, and a chunk it
     * discovers only once it has started running is a chunk fetched after
     * everything else. Naming it in the layout puts it alongside the rest.
     *
     * Null while Vite is serving hot, and null rather than an exception if
     * the manifest has no such chunk: a missing preload hint costs a round
     * trip, and a layout that throws costs the whole page.
     */
    private function chunkFor(string $locale): ?string
    {
        try {
            return Vite::asset("lang/{$locale}.json");
        } catch (Throwable) {
            return null;
        }
    }

    private function resolve(Request $request): string
    {
        /** @var array<int, string> $supported */
        $supported = array_map(
            'strval',
            array_keys((array) config('app.available_locales', ['en' => 'English'])),
        );

        if (Impersonation::isActive($request)) {
            $impersonationLocale = $request->session()->get(Impersonation::LOCALE_KEY);

            if (is_string($impersonationLocale) && in_array($impersonationLocale, $supported, true)) {
                return $impersonationLocale;
            }
        }

        $user = $request->user();

        if ($user !== null && in_array($user->locale, $supported, true)) {
            return $user->locale;
        }

        $session = $request->session()->get('locale');

        if (is_string($session) && in_array($session, $supported, true)) {
            return $session;
        }

        return Platform::defaultLocale();
    }
}

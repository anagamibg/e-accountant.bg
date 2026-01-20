<?php

namespace App\Http\Controllers;

use App\Support\Impersonation;
use App\Support\Referrer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Switches the interface language.
 *
 * The choice is stored on the account when signed in, and in the session for
 * visitors on the sign-in screen or superadmins viewing an impersonated
 * session (which must never mutate the target user's stored preference).
 */
class LocaleController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'locale' => ['required', 'string', Rule::in(array_keys(config('app.available_locales')))],
        ]);

        if ($validator->fails()) {
            throw (new ValidationException($validator))
                ->redirectTo(Referrer::within($request, route('home')));
        }

        /** @var array{locale: string} $validated */
        $validated = $validator->validated();

        if (Impersonation::isActive($request)) {
            $request->session()->put(Impersonation::LOCALE_KEY, $validated['locale']);

            return Referrer::back($request, route('home'));
        }

        $request->session()->put('locale', $validated['locale']);

        $user = $request->user();

        if ($user !== null) {
            $user->forceFill(['locale' => $validated['locale']])->save();
        }

        return Referrer::back($request, route('home'));
    }
}

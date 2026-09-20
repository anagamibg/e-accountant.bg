<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Setting;
use App\Support\Platform;
use App\Support\Referrer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Platform-wide settings.
 */
class SettingsController extends Controller
{
    /**
     * Editable keys with their defaults.
     *
     * @var array<string, mixed>
     */
    private const DEFAULTS = [
        'default_locale' => 'bg',
        // On by default, because a portal that never tells a client their
        // figures are ready is only half a portal.
        'email_enabled' => true,
        // Off by default: an invitation link already proves the person can
        // read the address, and a second step only locks people out.
        'require_email_verification' => false,
        'require_two_factor_for_admins' => false,
        'stale_after_days' => 45,
        'closing_account_prefixes' => ['12'],
    ];

    /**
     * Keys whose form control is a checkbox.
     *
     * A browser omits an unchecked box from the submission entirely, so these
     * are read from the request rather than from the validated data: relying
     * on what arrived would make every one of them impossible to switch off.
     *
     * @var array<int, string>
     */
    private const TOGGLES = [
        'email_enabled',
        'require_email_verification',
        'require_two_factor_for_admins',
    ];

    public function edit(): Response
    {
        $settings = [];

        foreach (self::DEFAULTS as $key => $default) {
            $settings[$key] = Setting::get($key, $default);
        }

        return Inertia::render('superadmin/settings', [
            'settings' => $settings,
            'locales' => config('app.available_locales'),
            // What the switches actually act on, so the page can say whether
            // mail would leave the server even with sending turned on.
            'mail' => [
                'transport' => (string) config('mail.default'),
                'from' => (string) config('mail.from.address'),
                'delivers' => ! in_array(config('mail.default'), ['log', 'array', 'null'], true),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'default_locale' => ['required', Rule::in(array_keys(config('app.available_locales')))],
            'stale_after_days' => ['required', 'integer', 'min:7', 'max:365'],
            'closing_account_prefixes' => ['required', 'array', 'min:1'],
            'closing_account_prefixes.*' => ['required', 'string', 'regex:/^\d{1,4}$/'],
        ]);

        foreach (self::TOGGLES as $key) {
            $validated[$key] = $request->boolean($key);
        }

        // A form submits numbers as strings, and the value is cast to JSON on
        // the way into the settings table: without this it comes back as "45".
        $validated['stale_after_days'] = (int) $validated['stale_after_days'];
        $validated['closing_account_prefixes'] = array_values(array_map(
            'strval',
            $validated['closing_account_prefixes'],
        ));

        $previousClosingPrefixes = Platform::closingAccountPrefixes();

        foreach ($validated as $key => $value) {
            Setting::put($key, $value);
        }

        // Changing global closing prefixes alters P&L figures for companies
        // without an explicit override; bump data_version so cached dashboard
        // aggregates recompute immediately instead of serving stale totals.
        if ($previousClosingPrefixes !== $validated['closing_account_prefixes']) {
            Company::query()->increment('data_version');
        }

        activity()
            ->causedBy($request->user())
            ->event('settings.updated')
            ->withProperties($validated)
            ->log('Updated platform settings');

        return Referrer::back($request, route('superadmin.settings.edit'))
            ->with('success', __('superadmin.settings_saved'));
    }
}

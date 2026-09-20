<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * Lightweight liveness endpoint.
 *
 * Replaces Laravel's stock /up HTML view, which loads Tailwind from
 * cdn.jsdelivr.net and fonts from fonts.bunny.net directly on the portal's
 * origin. Returning plain JSON avoids any third-party script or stylesheet
 * execution while staying compatible with health probes.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        try {
            Event::dispatch(new DiagnosingHealth);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['status' => 'down'], 500);
        }

        return response()->json(['status' => 'up']);
    }
}

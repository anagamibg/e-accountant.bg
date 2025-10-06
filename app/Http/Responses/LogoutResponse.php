<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * Clears Inertia's encrypted history key after logout so the Back button can
 * never re-render signed-out tenant screens.
 */
class LogoutResponse implements LogoutResponseContract
{
    public function toResponse($request): Response
    {
        if ($request->hasSession()) {
            Inertia::clearHistory();
        }

        return $request->wantsJson()
            ? new JsonResponse('', 204)
            : redirect(Fortify::redirects('logout', '/'));
    }
}

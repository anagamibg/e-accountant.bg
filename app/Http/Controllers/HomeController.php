<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Entry point of the site.
 *
 * A visitor gets the landing page — what the portal is and what it puts on
 * screen — with every route out of it leading to the sign-in form. Somebody
 * who is already signed in has no use for it and goes straight to the area
 * that matches their role.
 */
class HomeController extends Controller
{
    public function index(Request $request): RedirectResponse|Response
    {
        if ($request->user() !== null) {
            return $this->dashboard($request);
        }

        Inertia::clearHistory();

        return Inertia::render('home');
    }

    public function dashboard(Request $request): RedirectResponse
    {
        return redirect()->route($request->user()->role->homeRoute());
    }
}

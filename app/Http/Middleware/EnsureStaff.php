<?php

namespace App\Http\Middleware;

use App\Auth\SignIn;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * cetome staff only. Answers 404 to everyone else so the console stays invisible.
 *
 * Staff also need to have proved it's them in this session: a sign-in by any method (e-mail link or
 * code, passkey) or, for a session re-created by "Keep me signed in", one confirmation (passkey or
 * e-mail code). Owner 2026-11-16: a fresh sign-in is enough, whatever the method, so the console
 * stays reachable when the camera is busy (no Windows Hello) or the mailbox is down.
 */
class EnsureStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isStaff(), 404);

        $session = $request->session();
        $proved = $session->get(EnsureSessionIsValid::METHOD) !== SignIn::REMEMBER
            || (int) $session->get('auth.confirmed_at', 0) > 0;

        if (! $proved) {
            if ($request->expectsJson()) {
                return response()->json(['message' => __('auth.staff_confirm_required')], 423);
            }

            if ($request->isMethod('GET')) {
                $session->put('url.intended', $request->fullUrl());
            }

            return redirect()->route('auth.confirm')->with('error', __('auth.staff_confirm_required'));
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use App\Models\TeamAssignment;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RejectSuspendedCustomer
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ($user->status !== 'suspended' && ! $user->team_paused_at)) {
            return $next($request);
        }

        $user->tokens()->delete();

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($user->status !== 'suspended') {
            $notice = TeamAssignment::loginNotice($user);
            if ($request->is('api/*') || $request->expectsJson()) {
                return ApiResponse::error($notice['message'], $notice, 403);
            }

            return redirect()->route('login')->with('team_notice', $notice)
                ->withErrors(['username' => $notice['message']]);
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return ApiResponse::error(__('auth.account_suspended'), [], 401);
        }

        return redirect()->route('login')
            ->withErrors(['username' => __('auth.account_suspended')]);
    }
}

<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ApiIdentity
{
    public const COOKIE = 'idps_session';

    /** Another site cannot add this header without a CORS preflight, so it marks requests made by our own page. */
    public static function fromWebClient(Request $request): bool
    {
        return $request->header('X-IDPS-Client') === 'web';
    }

    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();
        $cookie = ! $bearer && self::fromWebClient($request) ? $request->cookie(self::COOKIE) : null;
        $secret = $bearer ?: $cookie;
        if (! $secret && app()->environment('testing') && $request->user()) {
            return $next($request);
        }
        abort_unless(is_string($secret) && $secret !== '', 401);
        $hash = hash('sha256', $secret);
        $token = DB::table('api_tokens')->where('token_hash', $hash)->where('expires_at', '>', now())->first();
        $user = $token ? User::find($token->user_id) : null;
        abort_unless($user && $user->active, 401);
        // Tabs share the cookie: a page still showing one user must not act as whoever signed in later.
        abort_if($cookie && $request->hasHeader('X-IDPS-User') && $request->header('X-IDPS-User') !== $user->id, 401);
        abort_if($user->must_change_password && ! $request->is('api/v1/auth/*'), 403, 'غيّر كلمة المرور المؤقتة أولًا.');
        $request->attributes->set('token_hash', $hash);
        $request->setUserResolver(fn () => $user);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Middleware\ApiIdentity;
use App\Models\User;
use App\Services\Governance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Cookie;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $user = User::where('email', $data['email'])->first();
        abort_unless($user && $user->active && Hash::check($data['password'], $user->password), 401, 'البريد الإلكتروني أو كلمة المرور غير صحيحة.');
        abort_if($user->password_expires_at?->isPast(), 401, 'انتهت صلاحية كلمة المرور المؤقتة. اطلب من المدير إصدار كلمة جديدة.');
        $token = bin2hex(random_bytes(32));
        $web = ApiIdentity::fromWebClient($request);
        DB::transaction(function () use ($request, $user, $token, $web) {
            DB::table('api_tokens')->where('user_id', $user->id)->where('expires_at', '<', now())->delete();
            if ($web && $request->cookie(ApiIdentity::COOKIE)) {
                DB::table('api_tokens')->where('token_hash', hash('sha256', (string) $request->cookie(ApiIdentity::COOKIE)))->delete();
            }
            DB::table('api_tokens')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHours(8), 'created_at' => now()]);
            $request->setUserResolver(fn () => $user);
            Governance::audit($request, 'login', 'users', $user->id, null, null);
        });
        $identity = ['user' => Governance::identity($user)];

        // Browsers get the token only in a cookie that page scripts cannot read.
        return $web
            ? response()->json($identity)->withCookie($this->cookie($request, $token))->header('Cache-Control', 'no-store')
            : response()->json(['token' => $token] + $identity)->header('Cache-Control', 'no-store');
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => Governance::identity($request->user())])->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request): JsonResponse
    {
        DB::transaction(function () use ($request) {
            DB::table('api_tokens')->where('token_hash', $request->attributes->get('token_hash'))->delete();
            Governance::audit($request, 'logout', 'users', $request->user()->id, null, null);
        });

        return response()->json(['data' => ['logged_out' => true]])->withCookie($this->cookie($request, null));
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:12|max:128|confirmed|different:current_password',
        ], [
            'password.min' => 'كلمة المرور الجديدة يجب ألا تقل عن 12 حرفًا.',
            'password.max' => 'كلمة المرور الجديدة أطول من المسموح.',
            'password.confirmed' => 'تأكيد كلمة المرور غير مطابق.',
            'password.different' => 'اختر كلمة مرور مختلفة عن الحالية.',
        ]);
        $attempts = 'password-change:'.$request->user()->id;
        abort_if(RateLimiter::tooManyAttempts($attempts, 5), 429, 'محاولات كثيرة. انتظر دقيقة ثم أعد المحاولة.');
        // Counted before the transaction: the database cache would roll the count back with a wrong password.
        RateLimiter::hit($attempts);
        DB::transaction(function () use ($request, $data) {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            if (! Hash::check($data['current_password'], $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'كلمة المرور الحالية غير صحيحة.']);
            }
            $user->password = $data['password'];
            $user->must_change_password = false;
            $user->password_expires_at = null;
            $user->save();
            DB::table('api_tokens')->where('user_id', $user->id)->where('token_hash', '!=', $request->attributes->get('token_hash', ''))->delete();
            Governance::audit($request, 'password_changed', 'users', $user->id, null, null);
        });
        RateLimiter::clear($attempts);

        return response()->json(['data' => ['changed' => true]]);
    }

    /** A session cookie: the browser drops it on close, and the server still ends the session after eight hours. */
    private function cookie(Request $request, ?string $token): Cookie
    {
        return new Cookie(ApiIdentity::COOKIE, $token, $token === null ? 1 : 0, '/api', null, config('session.secure') ?? $request->isSecure(), true, false, Cookie::SAMESITE_STRICT);
    }
}

<?php

namespace Tests\Feature;

use App\Http\Middleware\ApiIdentity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WebSessionTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Synthetic-old-2026!';

    private const WEB = ['X-IDPS-Client' => 'web'];

    private function user(): User
    {
        return User::factory()->create(['password' => Hash::make(self::PASSWORD)]);
    }

    /** @param array<string, string> $headers */
    private function send(string $method, string $path, ?string $cookie, array $data = [], array $headers = self::WEB): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers + ['Accept' => 'application/json', 'Content-Type' => 'application/json']);

        return $this->call($method, '/api/v1'.$path, [], $cookie === null ? [] : [ApiIdentity::COOKIE => $cookie], [], $server, json_encode($data));
    }

    private function login(User $user, ?string $existing = null, string $password = self::PASSWORD): string
    {
        return $this->send('POST', '/auth/login', $existing, ['email' => $user->email, 'password' => $password])->assertOk()->getCookie(ApiIdentity::COOKIE, false)->getValue();
    }

    public function test_browser_session_uses_a_protected_cookie_and_survives_until_logout(): void
    {
        $user = $this->user();
        $login = $this->send('POST', '/auth/login', null, ['email' => $user->email, 'password' => self::PASSWORD])->assertOk()->assertJsonMissingPath('token')->assertJsonPath('user.id', $user->id);
        $cookie = $login->getCookie(ApiIdentity::COOKIE, false);
        $this->assertSame([true, 'strict', '/api', 0], [$cookie->isHttpOnly(), $cookie->getSameSite(), $cookie->getPath(), $cookie->getExpiresTime()]);
        $this->assertDatabaseHas('api_tokens', ['user_id' => $user->id, 'token_hash' => hash('sha256', $cookie->getValue())]);

        $this->send('GET', '/auth/me', $cookie->getValue())->assertOk()->assertJsonPath('user.id', $user->id);
        $logout = $this->send('POST', '/auth/logout', $cookie->getValue())->assertOk();
        $this->assertLessThan(time(), $logout->getCookie(ApiIdentity::COOKIE, false)->getExpiresTime());
        $this->send('GET', '/auth/me', $cookie->getValue())->assertUnauthorized();
    }

    public function test_cookie_is_secure_over_https(): void
    {
        $user = $this->user();
        $response = $this->call('POST', 'https://localhost/api/v1/auth/login', [], [], [], $this->transformHeadersToServerVars(self::WEB + ['Accept' => 'application/json', 'Content-Type' => 'application/json']), json_encode(['email' => $user->email, 'password' => self::PASSWORD]));
        $this->assertTrue($response->assertOk()->getCookie(ApiIdentity::COOKIE, false)->isSecure());
    }

    public function test_cookie_needs_our_page_and_the_same_user(): void
    {
        $first = $this->user();
        $second = $this->user();
        $cookie = $this->login($first);
        $this->send('POST', '/auth/logout', $cookie, [], [])->assertUnauthorized();
        $this->send('GET', '/auth/me', $cookie, [], self::WEB + ['X-IDPS-User' => $first->id])->assertOk();

        // Another user signs in from a second tab of the same browser.
        $replaced = $this->login($second, $cookie);
        $this->send('GET', '/auth/me', $replaced, [], self::WEB + ['X-IDPS-User' => $first->id])->assertUnauthorized();
        $this->send('GET', '/auth/me', $cookie)->assertUnauthorized();
    }

    public function test_expired_and_disabled_sessions_end(): void
    {
        $user = $this->user();
        $cookie = $this->login($user);
        $this->travel(9)->hours();
        $this->send('GET', '/auth/me', $cookie)->assertUnauthorized();
        $this->travelBack();
        $user->active = false;
        $user->save();
        $this->send('GET', '/auth/me', $cookie)->assertUnauthorized();
    }

    public function test_password_change_requires_the_current_one_and_ends_other_sessions(): void
    {
        $user = $this->user();
        $other = $this->login($user);
        $cookie = $this->login($user);
        $new = 'Synthetic-new-2026!';
        $change = fn (string $current, string $password, string $confirm) => $this->send('POST', '/auth/password', $cookie, ['current_password' => $current, 'password' => $password, 'password_confirmation' => $confirm]);
        $change('wrong-password', $new, $new)->assertJsonValidationErrors('current_password');
        $change(self::PASSWORD, 'short', 'short')->assertJsonValidationErrors('password');
        $change(self::PASSWORD, $new, $new.'x')->assertJsonValidationErrors('password');
        $change(self::PASSWORD, self::PASSWORD, self::PASSWORD)->assertJsonValidationErrors('password');
        $this->send('GET', '/auth/me', $other)->assertOk();

        $change(self::PASSWORD, $new, $new)->assertOk();
        $this->send('GET', '/auth/me', $cookie)->assertOk();
        $this->send('GET', '/auth/me', $other)->assertUnauthorized();
        $this->send('POST', '/auth/login', null, ['email' => $user->email, 'password' => self::PASSWORD])->assertUnauthorized();
        $this->login($user, null, $new);
        $audit = DB::table('audit_logs')->where('action', 'password_changed')->sole();
        $this->assertSame([$user->id, null, null], [$audit->actor_id, $audit->before_json, $audit->after_json]);
    }

    public function test_password_guesses_are_limited(): void
    {
        // The deployed cache store: a counter written inside a rolled-back transaction would be lost.
        config(['cache.default' => 'database']);
        $cookie = $this->login($this->user());
        $colleague = $this->login($this->user());
        $guess = ['current_password' => 'guess', 'password' => 'Synthetic-new-2026!', 'password_confirmation' => 'Synthetic-new-2026!'];
        for ($i = 0; $i < 5; $i++) {
            $this->send('POST', '/auth/password', $cookie, $guess)->assertUnprocessable();
        }
        $this->send('POST', '/auth/password', $cookie, $guess)->assertTooManyRequests();
        $this->send('POST', '/auth/password', $colleague, $guess)->assertUnprocessable();
    }
}

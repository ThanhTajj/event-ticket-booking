<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_hashes_password_and_does_not_allow_role_assignment(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'New User',
            'email' => 'new-user@example.test',
            'password' => 'user-password',
            'role' => 'admin',
            'is_admin' => true,
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.name', 'New User')
            ->assertJsonPath('data.user.role', 'user')
            ->assertJsonMissingPath('data.user.password')
            ->assertJsonMissingPath('data.token');

        $user = User::where('email', 'new-user@example.test')->firstOrFail();

        $this->assertSame('user', $user->role);
        $this->assertTrue(Hash::check('user-password', $user->password));
        $this->assertNotSame('user-password', $user->password);
    }

    public function test_registration_rejects_duplicate_email_and_invalid_input(): void
    {
        User::factory()->create(['email' => 'existing@example.test']);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Existing User',
            'email' => 'existing@example.test',
            'password' => 'user-password',
        ])->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['email']);

        $this->postJson('/api/v1/auth/register', [
            'name' => ['invalid'],
            'email' => 'not-an-email',
            'password' => ['invalid'],
        ])->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['name', 'email', 'password']);
    }

    public function test_valid_login_returns_a_sanctum_token_and_safe_user_data(): void
    {
        $user = User::factory()->create([
            'email' => 'login@example.test',
            'password' => 'correct-password',
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'login@example.test',
            'password' => 'correct-password',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonMissingPath('data.user.password');

        $token = $response->json('data.token');
        $this->assertIsString($token);
        $this->assertNotSame('', $token);

        $storedToken = PersonalAccessToken::query()->firstOrFail();
        $this->assertNotSame($token, $storedToken->token);
        $this->assertSame($user->id, $storedToken->tokenable_id);
    }

    public function test_invalid_login_credentials_return_401(): void
    {
        User::factory()->create([
            'email' => 'login@example.test',
            'password' => 'correct-password',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'login@example.test',
            'password' => 'incorrect-password',
        ])->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Invalid credentials.');
    }

    public function test_logout_revokes_only_the_current_token(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $currentToken = $user->createToken('current')->plainTextToken;
        $anotherToken = $user->createToken('another')->plainTextToken;
        $otherUsersToken = $otherUser->createToken('other-user')->plainTextToken;
        $currentTokenId = PersonalAccessToken::findToken($currentToken)->id;
        $anotherTokenId = PersonalAccessToken::findToken($anotherToken)->id;
        $otherUsersTokenId = PersonalAccessToken::findToken($otherUsersToken)->id;

        $this->withToken($currentToken)->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $currentTokenId]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $anotherTokenId]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherUsersTokenId]);

        Auth::forgetGuards();
        $this->withToken($currentToken)->getJson('/api/v1/me')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($anotherToken)->getJson('/api/v1/me')->assertOk();
    }

    public function test_authenticated_user_can_retrieve_their_own_profile(): void
    {
        $user = User::factory()->create([
            'name' => 'Profile User',
            'email' => 'profile@example.test',
        ]);
        $token = $user->createToken('profile')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.name', 'Profile User')
            ->assertJsonPath('data.user.email', 'profile@example.test')
            ->assertJsonPath('data.user.role', 'user')
            ->assertJsonMissingPath('data.user.password');
    }

    public function test_unauthenticated_user_cannot_access_protected_profile(): void
    {
        $this->getJson('/api/v1/me')
            ->assertUnauthorized()
            ->assertJsonPath('success', false);
    }

    public function test_unauthenticated_api_request_without_accept_header_returns_json_401(): void
    {
        $this->call('GET', '/api/v1/me', [], [], [], ['HTTP_ACCEPT' => ''])
            ->assertUnauthorized()
            ->assertJsonPath('success', false);
    }

    public function test_web_request_accept_header_is_not_overridden(): void
    {
        Route::middleware('web')->get('/test/accept-header', fn (Request $request) => response()->json([
            'accept' => $request->header('Accept'),
        ]));

        $this->call('GET', '/test/accept-header', [], [], [], ['HTTP_ACCEPT' => 'text/html'])
            ->assertOk()
            ->assertJsonPath('accept', 'text/html');
    }

    public function test_admin_can_access_admin_middleware_routes(): void
    {
        $this->registerAdminTestRoute();

        $admin = User::forceCreate([
            'name' => 'Admin User',
            'email' => 'admin@example.test',
            'password' => 'admin-password',
            'role' => 'admin',
        ]);
        $adminToken = $admin->createToken('admin')->plainTextToken;

        $this->withToken($adminToken)->getJson('/api/v1/test/admin-only')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_normal_user_receives_403_from_admin_middleware_routes(): void
    {
        $this->registerAdminTestRoute();

        $user = User::factory()->create();
        $userToken = $user->createToken('user')->plainTextToken;

        $this->withToken($userToken)->getJson('/api/v1/test/admin-only')
            ->assertForbidden()
            ->assertJsonPath('success', false);
    }

    public function test_unauthenticated_user_receives_401_from_admin_middleware_routes(): void
    {
        $this->registerAdminTestRoute();
        $this->getJson('/api/v1/test/admin-only')->assertUnauthorized();
    }

    private function registerAdminTestRoute(): void
    {
        Route::middleware(['auth:sanctum', 'admin'])
            ->get('/api/v1/test/admin-only', fn () => response()->json(['success' => true]));
    }
}

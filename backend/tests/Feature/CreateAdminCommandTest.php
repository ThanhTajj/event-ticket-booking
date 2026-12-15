<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_an_admin_with_a_hashed_password(): void
    {
        $password = 'a-test-password';

        $this->artisan('app:create-admin')
            ->expectsQuestion('Name', 'Admin User')
            ->expectsQuestion('Email', 'new-admin@example.test')
            ->expectsQuestion('Password', $password)
            ->expectsQuestion('Password confirmation', $password)
            ->expectsOutput('Admin account created.')
            ->doesntExpectOutputToContain($password)
            ->assertSuccessful();

        $user = User::where('email', 'new-admin@example.test')->firstOrFail();

        $this->assertSame('Admin User', $user->name);
        $this->assertSame('admin', $user->role);
        $this->assertNotSame($password, $user->password);
        $this->assertTrue(Hash::check($password, $user->password));
    }

    public function test_it_does_not_promote_an_existing_user_with_the_same_email(): void
    {
        $user = User::factory()->create(['email' => 'existing@example.test']);
        $original = $user->refresh()->getAttributes();

        $this->artisan('app:create-admin')
            ->expectsQuestion('Name', 'Another Name')
            ->expectsQuestion('Email', 'existing@example.test')
            ->expectsQuestion('Password', 'a-test-password')
            ->expectsQuestion('Password confirmation', 'a-test-password')
            ->expectsOutput('The email has already been taken.')
            ->assertFailed();

        $this->assertSame($original, $user->fresh()->getAttributes());
        $this->assertSame('user', $user->fresh()->role);
        $this->assertSame(1, User::count());
    }

    public function test_it_rejects_a_mismatched_password_confirmation(): void
    {
        $this->artisan('app:create-admin')
            ->expectsQuestion('Name', 'Admin User')
            ->expectsQuestion('Email', 'new-admin@example.test')
            ->expectsQuestion('Password', 'a-test-password')
            ->expectsQuestion('Password confirmation', 'different-password')
            ->expectsOutput('The password field confirmation does not match.')
            ->doesntExpectOutputToContain('a-test-password')
            ->doesntExpectOutputToContain('different-password')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_it_rejects_invalid_input(): void
    {
        $this->artisan('app:create-admin')
            ->expectsQuestion('Name', '')
            ->expectsQuestion('Email', 'invalid-email')
            ->expectsQuestion('Password', str_repeat('a', 256))
            ->expectsQuestion('Password confirmation', str_repeat('a', 256))
            ->expectsOutput('The name field is required.')
            ->expectsOutput('The email field must be a valid email address.')
            ->expectsOutput('The password field must not be greater than 255 characters.')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_it_requires_a_password(): void
    {
        $this->artisan('app:create-admin')
            ->expectsQuestion('Name', 'Admin User')
            ->expectsQuestion('Email', 'new-admin@example.test')
            ->expectsQuestion('Password', '')
            ->expectsQuestion('Password confirmation', '')
            ->expectsOutput('The password field is required.')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_it_requires_interactive_input(): void
    {
        $this->artisan('app:create-admin', ['--no-interaction' => true])
            ->expectsOutput('This command requires interactive input.')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SuperAdminSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeding_requires_credentials_and_preserves_existing_passwords(): void
    {
        $email = 'owner@example.test';
        config(['app.initial_admin_email' => null, 'app.initial_admin_password' => null]);
        $this->seed(SuperAdminSeeder::class);
        $this->assertDatabaseCount('users', 0);

        $password = Str::random(32);
        config(['app.initial_admin_email' => $email, 'app.initial_admin_password' => $password]);
        $this->seed(SuperAdminSeeder::class);
        $admin = User::whereEmail($email)->sole();
        $this->assertTrue($admin->isSuperAdmin());
        $this->assertTrue(Hash::check($password, $admin->password));

        config(['app.initial_admin_password' => Str::random(32)]);
        $this->seed(SuperAdminSeeder::class);
        $this->assertTrue(Hash::check($password, $admin->refresh()->password));
    }

    public function test_incomplete_admin_credentials_are_rejected(): void
    {
        config(['app.initial_admin_email' => 'owner@example.test', 'app.initial_admin_password' => null]);
        $this->expectException(ValidationException::class);
        $this->seed(SuperAdminSeeder::class);
    }

    public function test_seeding_never_promotes_a_customer_with_the_same_email(): void
    {
        $user = User::factory()->create();
        config(['app.initial_admin_email' => $user->email, 'app.initial_admin_password' => Str::random(32)]);
        $this->seed(SuperAdminSeeder::class);
        $this->assertFalse($user->refresh()->isSuperAdmin());
    }
}

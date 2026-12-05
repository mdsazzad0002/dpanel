<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Listing and revoking the SSH keys of a server login account, which only the
 * primary panel user may do.
 */
class LoginUserSshKeyTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = str_repeat('a', 64);
        URL::defaults(['token' => $this->token]);
        config(['dpanel.execution_api_base_url' => 'http://127.0.0.1:9999']);
    }

    private function owner(): User
    {
        $owner = User::factory()->create(['id' => 1]);
        $owner->assignRole('admin');

        return $owner;
    }

    private function as(User $user): static
    {
        return $this->withoutMiddleware()->actingAs($user)->withSession(['panel_session_token' => $this->token]);
    }

    public function test_the_installed_keys_are_listed_without_an_audit_entry(): void
    {
        Http::fake(['*/api/v1/login-users' => Http::response([
            'success' => true,
            'data' => ['user' => 'root', 'keys' => [
                ['public_key' => 'ssh-ed25519 AAAA one', 'fingerprint' => 'SHA256:one'],
                ['public_key' => 'ssh-ed25519 AAAB two', 'fingerprint' => 'SHA256:two'],
            ]],
        ])]);

        $response = $this->as($this->owner())->post(route('security.login-users.control'), [
            'action' => 'list_ssh_keys', 'user' => 'root',
        ]);

        $response->assertOk();
        $response->assertJsonPath('keys.1.fingerprint', 'SHA256:two');
        // Reading the list is not a change, so it must not fill the audit log.
        $this->assertDatabaseMissing('activity_logs', ['action' => 'login_user.list_ssh_keys']);
    }

    public function test_a_key_is_revoked_and_the_rest_come_back(): void
    {
        Http::fake(['*/api/v1/login-users' => Http::response([
            'success' => true,
            'data' => ['user' => 'root', 'revoked' => 1, 'keys' => [
                ['public_key' => 'ssh-ed25519 AAAB two', 'fingerprint' => 'SHA256:two'],
            ]],
        ])]);

        $response = $this->as($this->owner())->post(route('security.login-users.control'), [
            'action' => 'revoke_ssh_key', 'user' => 'root', 'fingerprint' => '256 SHA256:one dpanel-root (ED25519)',
        ]);

        $response->assertOk();
        $response->assertJsonPath('revoked', 1);
        $response->assertJsonPath('keys.0.fingerprint', 'SHA256:two');
        Http::assertSent(fn ($request) => $request['action'] === 'revoke_ssh_key'
            && $request['user'] === 'root'
            && $request['fingerprint'] === '256 SHA256:one dpanel-root (ED25519)');
        $this->assertDatabaseHas('activity_logs', ['action' => 'login_user.revoke_ssh_key']);
    }

    public function test_revoking_without_naming_a_key_never_reaches_drust(): void
    {
        Http::fake(['*/api/v1/login-users' => Http::response(['success' => true, 'data' => []])]);

        $response = $this->as($this->owner())->post(route('security.login-users.control'), [
            'action' => 'revoke_ssh_key', 'user' => 'root',
        ]);

        $response->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_a_key_drust_does_not_have_becomes_a_422(): void
    {
        Http::fake(['*/api/v1/login-users' => Http::response([
            'success' => false, 'message' => 'That key is not installed for this account.',
        ])]);

        $response = $this->as($this->owner())->post(route('security.login-users.control'), [
            'action' => 'revoke_ssh_key', 'user' => 'root', 'fingerprint' => 'SHA256:gone',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'That key is not installed for this account.');
        $this->assertDatabaseMissing('activity_logs', ['action' => 'login_user.revoke_ssh_key']);
    }

    public function test_only_the_primary_panel_user_may_revoke(): void
    {
        // id 2: the first user created would otherwise be id 1, the very
        // account this check is meant to single out.
        $other = User::factory()->create(['id' => 2]);
        $other->assignRole('admin');
        Http::fake();

        $this->as($other)->post(route('security.login-users.control'), [
            'action' => 'revoke_ssh_key', 'user' => 'root', 'fingerprint' => 'SHA256:one',
        ])->assertForbidden();
        Http::assertNothingSent();
    }
}

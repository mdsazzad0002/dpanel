<?php

namespace Tests\Feature;

use App\Models\IpAddress;
use App\Models\User;
use App\Models\Website;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebsiteSshKeyTest extends TestCase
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

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        return $admin;
    }

    private function website(User $owner): Website
    {
        IpAddress::create(['address' => '203.0.113.9', 'interface' => 'eth0', 'mode' => 'static', 'is_main' => true]);

        return Website::create([
            'id' => (string) Str::uuid(), 'domain' => 'shop.test', 'hostname' => 'shop.test',
            'project_root' => '/home/shop', 'root_path' => '/home/shop/public_html', 'site_owner' => 'shop',
            'php_version' => '8.3', 'enable_ssl' => false, 'status' => 'live', 'type' => 'primary',
            'ssl_mode' => 'none', 'assigned_user_id' => $owner->id,
        ]);
    }

    private function as(User $user): static
    {
        return $this->withoutMiddleware()->actingAs($user)->withSession(['panel_session_token' => $this->token]);
    }

    public function test_the_page_shows_the_port_sshd_really_listens_on(): void
    {
        $admin = $this->admin();
        $website = $this->website($admin);
        Http::fake(['*/api/v1/ssh-key/status' => Http::response([
            'success' => true,
            'data' => ['user' => 'shop', 'exists' => true, 'shell' => '/bin/bash', 'can_login' => true, 'keys' => [], 'ssh_port' => 2222],
        ])]);

        $response = $this->as($admin)->get(route('websites.ssh-key.index', ['id' => $website->id]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('sshPort', 2222)
            ->where('sshHost', '203.0.113.9')
            ->where('sshStatus.can_login', true));
    }

    public function test_the_port_falls_back_to_22_when_drust_cannot_say(): void
    {
        $admin = $this->admin();
        $website = $this->website($admin);
        Http::fake(['*/api/v1/ssh-key/status' => Http::response(['success' => false, 'message' => 'down'], 500)]);

        $response = $this->as($admin)->get(route('websites.ssh-key.index', ['id' => $website->id]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('sshPort', 22)
            ->where('sshStatus.unavailable', true));
    }

    public function test_a_generated_key_is_returned_and_never_cached(): void
    {
        $admin = $this->admin();
        $website = $this->website($admin);
        Http::fake([
            '*/api/v1/ssh-key/status' => Http::response(['success' => true, 'data' => ['keys' => []]]),
            '*/api/v1/ssh-key/generate' => Http::response([
                'success' => true,
                'data' => ['public_key' => 'ssh-ed25519 AAAA test', 'fingerprint' => 'SHA256:abc'],
            ]),
        ]);

        $response = $this->as($admin)->post(route('websites.ssh-key.generate', ['id' => $website->id]), ['comment' => 'deploy']);

        $response->assertOk();
        $response->assertJsonPath('key.fingerprint', 'SHA256:abc');
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    public function test_a_drust_failure_becomes_a_422_with_its_message(): void
    {
        $admin = $this->admin();
        $website = $this->website($admin);
        Http::fake([
            '*/api/v1/ssh-key/status' => Http::response(['success' => true, 'data' => ['keys' => []]]),
            '*/api/v1/ssh-key/generate' => Http::response(['success' => false, 'message' => 'Login user has no home directory.'], 200),
        ]);

        $response = $this->as($admin)->post(route('websites.ssh-key.generate', ['id' => $website->id]), []);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Login user has no home directory.');
    }

    public function test_a_key_is_revoked_and_the_remaining_keys_come_back(): void
    {
        $admin = $this->admin();
        $website = $this->website($admin);
        Http::fake([
            '*/api/v1/ssh-key/status' => Http::response(['success' => true, 'data' => ['keys' => []]]),
            '*/api/v1/ssh-key/revoke' => Http::response([
                'success' => true,
                'data' => ['revoked' => 1, 'keys' => [['public_key' => 'ssh-ed25519 AAAB other', 'fingerprint' => 'SHA256:def']]],
            ]),
        ]);

        $response = $this->as($admin)->delete(route('websites.ssh-key.revoke', ['id' => $website->id]), [
            'fingerprint' => '256 SHA256:abc deploy (ED25519)',
        ]);

        $response->assertOk();
        $response->assertJsonPath('revoked', 1);
        $response->assertJsonPath('keys.0.fingerprint', 'SHA256:def');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/ssh-key/revoke')
            && $request['site_owner'] === 'shop'
            && $request['fingerprint'] === '256 SHA256:abc deploy (ED25519)');
        $this->assertDatabaseHas('activity_logs', ['action' => 'website.ssh_key.revoke', 'subject_id' => $website->id]);
    }

    public function test_revoking_without_naming_a_key_is_rejected(): void
    {
        $admin = $this->admin();
        $website = $this->website($admin);
        Http::fake(['*/api/v1/ssh-key/status' => Http::response(['success' => true, 'data' => ['keys' => []]])]);

        $response = $this->as($admin)->delete(route('websites.ssh-key.revoke', ['id' => $website->id]), []);

        $response->assertStatus(422);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/v1/ssh-key/revoke'));
    }

    public function test_a_key_drust_does_not_have_becomes_a_422(): void
    {
        $admin = $this->admin();
        $website = $this->website($admin);
        Http::fake([
            '*/api/v1/ssh-key/revoke' => Http::response(['success' => false, 'message' => 'That key is not installed for this website.'], 200),
        ]);

        $response = $this->as($admin)->delete(route('websites.ssh-key.revoke', ['id' => $website->id]), ['fingerprint' => 'SHA256:gone']);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'That key is not installed for this website.');
        $this->assertDatabaseMissing('activity_logs', ['action' => 'website.ssh_key.revoke']);
    }

    public function test_someone_elses_website_cannot_have_its_keys_revoked(): void
    {
        $other = User::factory()->create();
        $website = $this->website($other);
        $reseller = User::factory()->create();
        $reseller->assignRole('reseller');

        $this->as($reseller)
            ->delete(route('websites.ssh-key.revoke', ['id' => $website->id]), ['fingerprint' => 'SHA256:abc'])
            ->assertNotFound();
    }

    public function test_someone_elses_website_is_not_found(): void
    {
        $other = User::factory()->create();
        $website = $this->website($other);
        $reseller = User::factory()->create();
        $reseller->assignRole('reseller');

        $this->as($reseller)->get(route('websites.ssh-key.index', ['id' => $website->id]))->assertNotFound();
    }
}

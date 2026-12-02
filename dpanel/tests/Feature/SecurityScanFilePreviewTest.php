<?php

namespace Tests\Feature;

use App\Models\SecurityFinding;
use App\Models\SecurityScan;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class SecurityScanFilePreviewTest extends TestCase
{
    private string $token;

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = str_repeat('f', 64);
        URL::defaults(['token' => $this->token]);
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->string('role')->nullable();
            $table->timestamps();
        });
        Schema::create('websites', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('domain');
            $table->string('root_path')->nullable();
            $table->unsignedBigInteger('assigned_user_id')->nullable();
            $table->unsignedBigInteger('assigned_reseller_id')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_09_28_100000_create_security_center_tables.php'))->up();

        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dpanel-scan-preview-'.bin2hex(random_bytes(8));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            foreach (scandir($this->root) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..' && is_file($this->root.DIRECTORY_SEPARATOR.$entry)) {
                    unlink($this->root.DIRECTORY_SEPARATOR.$entry);
                }
            }
            rmdir($this->root);
        }

        parent::tearDown();
    }

    public function test_scan_findings_expose_raw_text_and_jpg_png_previews(): void
    {
        $user = User::factory()->create();
        $user->assignRole('general');
        $this->website($user);
        file_put_contents($this->root.DIRECTORY_SEPARATOR.'sample.php', '<?php echo "raw";');
        file_put_contents($this->root.DIRECTORY_SEPARATOR.'sample.png', 'png data');
        $scan = $this->scan();
        $textFinding = $this->finding($scan, 'sample.php');
        $imageFinding = $this->finding($scan, 'sample.png');
        $asUser = fn () => $this->withoutMiddleware()->actingAs($user)->withSession(['panel_session_token' => $this->token]);

        $asUser()->get("/dpt{$this->token}/security/center/scans/{$scan->id}/findings")
            ->assertOk()
            ->assertJsonPath('findings.0.file_available', true)
            ->assertJsonPath('findings.1.file_available', true);

        $textResponse = $asUser()->get("/dpt{$this->token}/security/center/scans/{$scan->id}/findings/{$textFinding->id}/file");
        $textResponse
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('<?php echo "raw";', $textResponse->getContent());

        $asUser()->get("/dpt{$this->token}/security/center/scans/{$scan->id}/findings/{$imageFinding->id}/file?image=1")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_scan_file_preview_rejects_traversal_and_other_users(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole('general');
        $other = User::factory()->create();
        $other->assignRole('general');
        $this->website($owner);
        $scan = $this->scan();
        $finding = $this->finding($scan, '../outside.php');
        $url = "/dpt{$this->token}/security/center/scans/{$scan->id}/findings/{$finding->id}/file";

        $this->withoutMiddleware()->actingAs($owner)->withSession(['panel_session_token' => $this->token])
            ->get($url)->assertNotFound();
        $this->withoutMiddleware()->actingAs($other)->withSession(['panel_session_token' => $this->token])
            ->get($url)->assertNotFound();
    }

    private function website(User $owner): void
    {
        DB::table('websites')->insert([
            'id' => 'site-1',
            'domain' => 'example.test',
            'root_path' => $this->root,
            'assigned_user_id' => $owner->id,
        ]);
    }

    private function scan(): SecurityScan
    {
        return SecurityScan::query()->create([
            'website_id' => 'site-1',
            'scan_type' => 'full',
            'status' => 'completed',
        ]);
    }

    private function finding(SecurityScan $scan, string $path): SecurityFinding
    {
        return SecurityFinding::query()->create([
            'scan_id' => $scan->id,
            'website_id' => $scan->website_id,
            'rule_id' => 'DP-PHP-001',
            'severity' => 'high',
            'category' => 'php',
            'title' => 'Test finding',
            'file_path' => $path,
            'fingerprint' => sha1($scan->id.'|'.$path),
        ]);
    }
}

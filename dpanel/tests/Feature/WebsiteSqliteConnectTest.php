<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsurePanelSessionIsValid;
use App\Models\User;
use App\Models\Website;
use App\Services\Filemanager\FilemanagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A project that already ships its own .sqlite file has no database record,
 * so the website's Database Connection panel has to find the file itself.
 */
class WebsiteSqliteConnectTest extends TestCase
{
    use RefreshDatabase;

    private const SESSION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $root = '';

    private string $sqlitePath = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/dpanel-sqlite-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/database', 0o755, true);
        $this->sqlitePath = $this->root.'/database/database.sqlite';
        file_put_contents($this->sqlitePath, '');
        file_put_contents($this->root.'/.env', "DB_CONNECTION=mysql\nDB_DATABASE=old\n");

        Website::query()->create([
            'id' => 'site-1',
            'domain' => 'example.test',
            'status' => 'active',
            'type' => 'primary',
            'php_version' => '8.3',
            'site_owner' => 'exampleuser',
            'root_path' => $this->root,
        ]);

        config(['dpanel.execution_api_base_url' => 'http://drust.test']);
    }

    protected function tearDown(): void
    {
        foreach ([$this->sqlitePath, $this->root.'/.env'] as $file) {
            @unlink($file);
        }
        @rmdir($this->root.'/database');
        @rmdir($this->root);

        parent::tearDown();
    }

    public function test_a_sqlite_file_in_the_website_root_is_offered_as_a_row(): void
    {
        $this->mockFilemanager();

        $connection = $this->asUser($this->admin())
            ->get(route('websites.manage', ['token' => self::SESSION, 'id' => 'site-1']))
            ->assertOk()
            ->viewData('page')['props']['databaseConnection'];

        $this->assertTrue($connection['available']);
        $this->assertSame([[
            'id' => 'file:'.$this->sqlitePath,
            'database_name' => 'database.sqlite',
            'database_user' => '',
            'engine' => 'sqlite',
            'sqlite_path' => $this->sqlitePath,
            'detected' => true,
        ]], $connection['databases']);
    }

    public function test_connecting_a_detected_file_writes_it_into_the_project(): void
    {
        $this->mockFilemanager();
        Http::fake(['*/api/v1/database-config' => Http::response(['success' => true, 'message' => 'ok'])]);

        $this->asUser($this->admin())
            ->postJson(route('websites.project-database.connect', ['token' => self::SESSION, 'id' => 'site-1']), [
                'database_id' => 'file:'.$this->sqlitePath,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/v1/database-config')
            && $request['engine'] === 'sqlite'
            && $request['database_name'] === $this->sqlitePath
            && $request['database_user'] === ''
            && $request['database_host'] === '');
    }

    public function test_a_sqlite_path_outside_the_website_is_refused(): void
    {
        $this->mockFilemanager();
        Http::fake();

        $this->asUser($this->admin())
            ->postJson(route('websites.project-database.connect', ['token' => self::SESSION, 'id' => 'site-1']), [
                'database_id' => 'file:/etc/secret.sqlite',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'That SQLite file is not inside this website.');

        Http::assertNothingSent();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function asUser(User $user): static
    {
        return $this->withoutMiddleware(EnsurePanelSessionIsValid::class)
            ->withSession(['panel_session_token' => self::SESSION])
            ->actingAs($user);
    }

    private function mockFilemanager(): void
    {
        $this->mock(FilemanagerService::class, function ($mock): void {
            $mock->shouldReceive('inspectWebsiteApplication')
                ->andReturn(['detected_app' => 'laravel', 'root_path' => $this->root]);
            $mock->shouldReceive('fileExists')->andReturn(true);
            $mock->shouldReceive('runArtisanCommand')->andReturn(['success' => true, 'output' => '', 'exit_code' => 0]);
            $mock->shouldReceive('browseDirectory')->andReturn(['current_path' => '', 'items' => [], 'directory_tree' => []]);
        });
    }
}

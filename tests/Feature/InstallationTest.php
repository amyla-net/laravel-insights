<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\DailyReports;
use Amyla\Insights\Insights;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class InstallationTest extends TestCase
{
    private string $directory;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->directory = sys_get_temp_dir().'/amyla-install-'.bin2hex(random_bytes(12));
        mkdir($this->directory.'/migrations', 0700, true);
        mkdir($this->directory.'/config', 0700);
        $app->useDatabasePath($this->directory);
        $app->useConfigPath($this->directory.'/config');
        $app['config']->set('database.migrations.update_date_on_publish', true);
        $app['config']->set('insights', require __DIR__.'/../../config/insights.php');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_event_outbox_requires_one_extra_migration_and_is_idempotent(): void
    {
        config(['insights.project' => 'example-shop', 'app.url' => 'https://shop.example.org', 'insights.schema_version' => 4]);
        $this->artisan('insights:install --events')->assertSuccessful();
        $this->artisan('insights:install --events')->assertSuccessful();
        $files = glob($this->directory.'/migrations/*.php');
        $this->assertCount(3, $files);
        foreach ($files as $file) {
            (require $file)->up();
        }
        $this->artisan('insights:doctor')->assertSuccessful();
        $this->assertFalse(Insights::enabled());
    }

    public function test_interactive_install_publishes_once_without_enabling_or_migrating(): void
    {
        Http::fake();
        $this->artisan('insights:install --config')
            ->expectsQuestion('Project slug from Amyla Insights', 'example-shop')
            ->expectsOutputToContain('AMYLA_INSIGHTS_PROJECT=example-shop')
            ->assertSuccessful();

        $files = glob($this->directory.'/migrations/*.php');
        $this->assertCount(2, $files);
        $this->assertStringEndsWith('_create_amyla_insights_days_table.php', $files[0]);
        $this->assertStringEndsWith('_scope_amyla_insights_days_by_project.php', $files[1]);
        $this->assertFileExists($this->directory.'/config/insights.php');
        file_put_contents($this->directory.'/config/insights.php', 'custom');
        $this->travel(1)->minute();
        $this->artisan('insights:install --project=example-shop --config')->assertSuccessful();
        $this->assertSame('custom', file_get_contents($this->directory.'/config/insights.php'));
        $this->assertSame($files, glob($this->directory.'/migrations/*.php'));
        $this->assertFalse(Schema::hasTable('amyla_insights_days'));
        $this->assertFalse(Insights::enabled());
        $this->assertFalse(config('insights.send_enabled'));
        $this->assertFalse(config('insights.schedule'));
        Http::assertNothingSent();

        $this->artisan('insights:doctor')->assertFailed();
        config(['insights.project' => 'example-shop', 'app.url' => 'https://shop.example.org']);
        $this->artisan('insights:doctor')->expectsOutputToContain('migrations')->assertFailed();
        foreach ($files as $file) {
            (require $file)->up();
        }
        $this->artisan('insights:doctor')->expectsOutputToContain('Local checks passed')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_reinstalling_over_project_scoped_reports_preserves_pending_revisions(): void
    {
        Http::fake();
        config(['insights.project' => 'example-shop', 'app.url' => 'https://shop.example.org']);
        $this->artisan('insights:install')->assertSuccessful();
        $files = glob($this->directory.'/migrations/*.php');
        foreach ($files as $file) {
            (require $file)->up();
        }
        config(['insights.enabled' => true]);
        $reports = app(DailyReports::class);
        $reports->record('shop.example.org', now('UTC')->toDateString(), null, ['order.confirmed']);
        $before = DB::table('amyla_insights_days')->sole();
        config(['insights.enabled' => false]);
        $this->artisan('insights:install')->assertSuccessful();
        $this->artisan('insights:doctor')->expectsOutput('Managed schedule: off')->assertSuccessful();
        $this->assertSame($files, glob($this->directory.'/migrations/*.php'));
        $this->assertEquals($before, DB::table('amyla_insights_days')->sole());
        $this->assertCount(1, $reports->pending());
        Http::assertNothingSent();
    }

    public function test_existing_table_or_partial_publish_blocks_duplicate_migrations(): void
    {
        $path = $this->directory.'/migrations/';
        $this->artisan('insights:install --project=Bad_Project')->assertExitCode(2);
        config(['insights.project' => 'example-site']);
        $this->artisan('insights:install --project=another-site')->assertFailed();
        Schema::create('amyla_insights_days', fn ($table) => $table->id());
        $this->artisan('insights:install')->assertFailed();
        $this->assertSame([], glob($path.'*.php'));
        Schema::drop('amyla_insights_days');
        touch($path.'2026_01_01_010203_create_amyla_insights_days_table.php');
        $this->artisan('insights:install')->assertFailed();
        $this->assertCount(1, glob($path.'*.php'));
    }
}

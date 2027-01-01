<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\DailyReports;
use Amyla\Insights\EventOutbox;
use Amyla\Insights\Insights;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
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

    /** @return list<string> */
    private function publishedMigrations(): array
    {
        $files = glob($this->directory.'/migrations/*.php');
        $this->assertIsArray($files);

        return $files;
    }

    public function test_event_outbox_requires_one_extra_migration_and_is_idempotent(): void
    {
        config(['insights.project' => 'example-shop', 'app.url' => 'https://shop.example.org', 'insights.schema_version' => 4]);
        $this->pendingCommand('insights:install --events')->assertSuccessful();
        $this->pendingCommand('insights:install --events')->assertSuccessful();
        $files = $this->publishedMigrations();
        $this->assertCount(3, $files);
        foreach ($files as $file) {
            (require $file)->up();
        }
        $this->pendingCommand('insights:doctor')->assertSuccessful();
        $this->assertFalse(Insights::enabled());
    }

    #[TestWith([false], 'empty outbox')]
    #[TestWith([true], 'pending event')]
    public function test_rollback_preserves_the_published_event_table_and_migration_history(bool $pending): void
    {
        config(['insights.project' => 'example-shop', 'app.url' => 'https://shop.example.org', 'insights.schema_version' => 4]);
        $this->pendingCommand('insights:install --events')->assertSuccessful();
        $this->pendingCommand('migrate')->assertSuccessful();
        $migrator = app('migrator');
        $history = $migrator->getRepository()->getRan();
        $this->assertTrue($history !== []);
        $this->assertStringEndsWith('_create_amyla_insights_events_table', $history[array_key_last($history)]);

        if ($pending) {
            config(['insights.enabled' => true]);
            Insights::recordEvent('signup', 'shop.example.org');
        }
        $before = DB::table(EventOutbox::TABLE)->get()->all();
        $this->assertCount($pending ? 1 : 0, $before);

        DB::enableQueryLog();
        try {
            $migrator->rollback([database_path('migrations')], ['step' => 1]);
            $this->fail('The event migration must refuse an automatic rollback.');
        } catch (LogicException $error) {
            $this->assertStringContainsString(EventOutbox::TABLE, $error->getMessage());
        } finally {
            DB::disableQueryLog();
        }

        // Even a read to decide whether to drop the table would reintroduce a race.
        $this->assertStringNotContainsString(EventOutbox::TABLE, implode(' ', array_column(DB::getQueryLog(), 'query')));
        $this->assertSame($history, $migrator->getRepository()->getRan());
        $this->assertTrue(Schema::hasTable(EventOutbox::TABLE));
        $this->assertEquals($before, DB::table(EventOutbox::TABLE)->get()->all());
    }

    public function test_event_install_validates_existing_tables_before_publishing_any_migration(): void
    {
        Schema::create(EventOutbox::TABLE, fn ($table) => $table->id());
        $this->pendingCommand('insights:install --project=example-shop --events')->assertFailed();
        $this->assertSame([], $this->publishedMigrations());
    }

    public function test_interactive_install_publishes_once_without_enabling_or_migrating(): void
    {
        Http::fake();
        $this->pendingCommand('insights:install --config')
            ->expectsQuestion('Project slug from Amyla Insights', 'example-shop')
            ->expectsOutputToContain('AMYLA_INSIGHTS_PROJECT=example-shop')
            ->assertSuccessful();

        $files = $this->publishedMigrations();
        $this->assertCount(2, $files);
        $this->assertStringEndsWith('_create_amyla_insights_days_table.php', $files[0]);
        $this->assertStringEndsWith('_scope_amyla_insights_days_by_project.php', $files[1]);
        $this->assertFileExists($this->directory.'/config/insights.php');
        file_put_contents($this->directory.'/config/insights.php', 'custom');
        $this->travel(1)->minute();
        $this->pendingCommand('insights:install --project=example-shop --config')->assertSuccessful();
        $this->assertSame('custom', file_get_contents($this->directory.'/config/insights.php'));
        $this->assertSame($files, $this->publishedMigrations());
        $this->assertFalse(Schema::hasTable('amyla_insights_days'));
        $this->assertFalse(Insights::enabled());
        $this->assertFalse(config('insights.send_enabled'));
        $this->assertFalse(config('insights.schedule'));
        Http::assertNothingSent();

        $this->pendingCommand('insights:doctor')->assertFailed();
        config(['insights.project' => 'example-shop', 'app.url' => 'https://shop.example.org']);
        $this->pendingCommand('insights:doctor')->expectsOutputToContain('migrations')->assertFailed();
        foreach ($files as $file) {
            (require $file)->up();
        }
        $this->pendingCommand('insights:doctor')->expectsOutputToContain('Local checks passed')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_reinstalling_over_project_scoped_reports_preserves_pending_revisions(): void
    {
        Http::fake();
        config(['insights.project' => 'example-shop', 'app.url' => 'https://shop.example.org']);
        $this->pendingCommand('insights:install')->assertSuccessful();
        $files = $this->publishedMigrations();
        foreach ($files as $file) {
            (require $file)->up();
        }
        config(['insights.enabled' => true]);
        $reports = app(DailyReports::class);
        $reports->record('shop.example.org', now('UTC')->toDateString(), null, ['order.confirmed']);
        $before = DB::table('amyla_insights_days')->sole();
        config(['insights.enabled' => false]);
        $this->pendingCommand('insights:install')->assertSuccessful();
        $this->pendingCommand('insights:doctor')->expectsOutput('Managed schedule: off')->assertSuccessful();
        $this->assertSame($files, $this->publishedMigrations());
        $this->assertEquals($before, DB::table('amyla_insights_days')->sole());
        $this->assertCount(1, $reports->pending());
        Http::assertNothingSent();
    }

    public function test_existing_table_or_partial_publish_blocks_duplicate_migrations(): void
    {
        $path = $this->directory.'/migrations/';
        $this->pendingCommand('insights:install --project=Bad_Project')->assertExitCode(2);
        config(['insights.project' => 'example-site']);
        $this->pendingCommand('insights:install --project=another-site')->assertFailed();
        Schema::create('amyla_insights_days', fn ($table) => $table->id());
        $this->pendingCommand('insights:install')->assertFailed();
        $this->assertSame([], $this->publishedMigrations());
        Schema::drop('amyla_insights_days');
        touch($path.'2026_01_01_010203_create_amyla_insights_days_table.php');
        $this->pendingCommand('insights:install')->assertFailed();
        $this->assertCount(1, $this->publishedMigrations());
    }
}

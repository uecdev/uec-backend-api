<?php

namespace App\Console\Commands;

use App\Models\SampleRecord;
use App\Services\Audit\AuditLogger;
use Database\Seeders\SampleContentSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('uec:sample:seed
    {--allow-production : Required in production. Seeds content only: no sample account, no placeholder pages}
    {--content-only : Outside production, also skip the sample account and placeholder pages}
    {--force : Skip the confirmation prompt in production}')]
#[Description('Add the sample content from docs/UEC-Designs; remove it again with uec:sample:remove')]
class SeedSampleContent extends Command
{
    public function handle(AuditLogger $audit): int
    {
        $production = app()->isProduction();

        if ($production && ! $this->option('allow-production')) {
            $this->error('This is production. Re-run with --allow-production to add sample content that real users will see.');

            return self::FAILURE;
        }
        if ($production) {
            $this->warn('Production: content only. No sample account and no placeholder pages are created.');
            $this->line('Real users will see these hymns, readings, lessons, events and branches until you run uec:sample:remove.');
            if (! $this->option('force') && ! $this->confirm('Add sample content to production?')) {
                $this->info('Nothing was seeded.');

                return self::SUCCESS;
            }
        }

        $before = SampleRecord::query()->count();

        $seeder = $this->laravel->make(SampleContentSeeder::class);
        $seeder->allowProduction = $production;
        $seeder->withDemoExtras = ! $this->option('content-only');
        $seeder->setContainer($this->laravel)->setCommand($this)->__invoke();

        $added = SampleRecord::query()->count() - $before;
        $audit->log('sample_content.seeded', description: "Sample content seeded ({$added} rows)", properties: [
            'rows' => $added,
            'environment' => app()->environment(),
            'content_only' => $production || (bool) $this->option('content-only'),
        ], actorType: 'system');

        return self::SUCCESS;
    }
}

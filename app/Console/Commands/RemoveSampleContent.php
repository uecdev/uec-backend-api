<?php

namespace App\Console\Commands;

use App\Services\Audit\AuditLogger;
use App\Services\Content\SampleContentRemover;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('uec:sample:remove
    {--dry-run : Show what would be removed}
    {--include-edited : Also remove sample rows someone edited after seeding}
    {--force : Skip the confirmation prompt in production}')]
#[Description('Remove the rows uec:sample:seed (or SampleContentSeeder) created, and nothing else')]
class RemoveSampleContent extends Command
{
    private const LABELS = [
        'hymn' => 'Hymns', 'devotional_edition' => 'Daily Delight editions', 'devotional_entry' => 'Daily Delight readings',
        'ss_manual' => 'Sunday School manuals', 'ss_lesson' => 'Sunday School lessons', 'ss_plan_week' => 'Lesson plan weeks',
        'event' => 'Events', 'branch' => 'Branches', 'page' => 'Pages', 'user' => 'Sample accounts',
    ];

    public function handle(SampleContentRemover $remover, AuditLogger $audit): int
    {
        $dry = (bool) $this->option('dry-run');
        $includeEdited = (bool) $this->option('include-edited');

        $preview = $remover->remove(dryRun: true, includeEdited: $includeEdited);
        $this->table(['Content', $dry ? 'Would remove' : 'Remove', 'Keep (edited or still in use)'], collect(self::LABELS)
            ->map(fn ($label, $type) => [$label, $preview[$type]['removed'] ?? 0, $preview[$type]['kept'] ?? 0])->values()->all());

        $total = array_sum(array_column($preview, 'removed'));
        if ($total === 0) {
            $this->info('No sample content to remove.');

            return self::SUCCESS;
        }
        if ($dry) {
            return self::SUCCESS;
        }
        if (app()->isProduction() && ! $this->option('force') && ! $this->confirm("Delete these {$total} sample rows from production?")) {
            $this->info('Nothing was removed.');

            return self::SUCCESS;
        }

        $report = $remover->remove(includeEdited: $includeEdited);
        $removed = array_sum(array_column($report, 'removed'));
        $audit->log('sample_content.removed', description: "Sample content removed ({$removed} rows)", properties: [
            'removed' => array_map(fn ($r) => $r['removed'], $report),
            'kept' => array_map(fn ($r) => $r['kept'], $report),
            'include_edited' => $includeEdited,
        ], actorType: 'system');

        $kept = array_sum(array_column($report, 'kept'));
        $this->info("Removed {$removed} sample rows.".($kept ? " Kept {$kept}: edited after seeding or still holding real content (--include-edited removes edited ones)." : ''));

        return self::SUCCESS;
    }
}

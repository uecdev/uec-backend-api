<?php

namespace App\Services\Content;

use App\Models\DevotionalEntry;
use App\Models\Favourite;
use App\Models\Hymn;
use App\Models\Program;
use App\Models\SampleRecord;
use App\Models\SsLesson;
use App\Models\SsPlanWeek;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Deletes the rows SampleContentSeeder created (as recorded in sample_records) and nothing else.
 *
 * A sample row that someone edited after seeding is kept, because the content team may have
 * turned it into real content; pass $includeEdited to remove those too. Editions and manuals
 * are removed only once no entries, lessons or plan weeks are left in them. Favourites and
 * programs that point at removed hymns or lessons are cleaned up.
 */
class SampleContentRemover
{
    /** Rows edited within this many seconds of being seeded still count as untouched. */
    private const EDIT_GRACE_SECONDS = 60;

    /** Order matters: children before the edition or manual that holds them. */
    private const ORDER = ['ss_plan_week', 'ss_lesson', 'ss_manual', 'devotional_entry', 'devotional_edition', 'hymn', 'event', 'branch', 'page', 'user'];

    /** Containers and accounts change for other reasons (bundle sizes, sign-ins), so "edited" doesn't apply. */
    private const NO_EDIT_CHECK = ['ss_manual', 'devotional_edition', 'user'];

    public function __construct(private readonly ContentCache $cache) {}

    /** @return array<string, array{removed: int, kept: int}> */
    public function remove(bool $dryRun = false, bool $includeEdited = false): array
    {
        $report = [];
        $removedIds = array_fill_keys(self::ORDER, []);
        $years = [];

        $run = function () use ($dryRun, $includeEdited, &$report, &$removedIds, &$years) {
            foreach (self::ORDER as $type) {
                [$remove, $kept, $records] = $this->partition($type, $includeEdited);

                if (in_array($type, ['ss_manual', 'devotional_edition'], true)) {
                    // Keep a container that still holds real (or edited) rows; removing it would cascade or fail.
                    [$remove, $held] = $remove->partition(fn (Model $m) => ! $this->holdsRows($type, (int) $m->getKey(), $removedIds));
                    $kept = $kept->merge($held);
                }

                $report[$type] = ['removed' => $remove->count(), 'kept' => $kept->count()];
                $years = array_merge($years, $this->yearsOf($type, $remove));
                $removedIds[$type] = $remove->modelKeys();

                if (! $dryRun) {
                    $this->delete($type, $remove);
                    // Forget records of removed rows and of rows that were already deleted by hand.
                    $gone = $records->keys()->diff($kept->map(fn (Model $m) => (string) $m->getKey()));
                    SampleRecord::query()->where('record_type', $type)->whereIn('record_key', $gone->all())->delete();
                }
            }

            if (! $dryRun) {
                $this->cleanReferences($removedIds['hymn'], $removedIds['ss_lesson']);
            }
        };

        $dryRun ? $run() : DB::transaction($run);

        if (! $dryRun) {
            $this->cache->forgetHymnCatalogue();
            foreach (array_unique($years) as $year) {
                $this->cache->rebuildDevotionalBundle($year);
                $this->cache->rebuildManualBundle($year);
            }
        }

        return $report;
    }

    /** @return array{0: Collection<int, Model>, 1: Collection<int, Model>, 2: \Illuminate\Support\Collection<string, SampleRecord>} [to remove, kept as edited, records] */
    private function partition(string $type, bool $includeEdited): array
    {
        $records = SampleRecord::query()->where('record_type', $type)->get()->keyBy('record_key');
        $class = SampleRecord::TYPES[$type];
        $rows = $records->isEmpty() ? new Collection : $class::query()->whereKey($records->keys()->all())->get();

        [$kept, $remove] = $rows->partition(function (Model $row) use ($type, $records, $includeEdited) {
            if ($includeEdited || in_array($type, self::NO_EDIT_CHECK, true) || ! $row->updated_at) {
                return false;
            }

            return $row->updated_at->gt($records[(string) $row->getKey()]->created_at->addSeconds(self::EDIT_GRACE_SECONDS));
        });

        return [$remove->values(), $kept->values(), $records];
    }

    /**
     * Whether an edition or manual would still hold rows after this run. Rows already chosen
     * for removal are excluded, so a dry run gives the same answer as a real run.
     *
     * @param  array<string, list<int|string>>  $removedIds
     */
    private function holdsRows(string $type, int $year, array $removedIds): bool
    {
        if ($type === 'devotional_edition') {
            return DevotionalEntry::query()->where('edition_year', $year)
                ->whereNotIn('id', $removedIds['devotional_entry'])->exists();
        }

        return SsLesson::query()->where('manual_year', $year)->whereNotIn('id', $removedIds['ss_lesson'])->exists()
            || SsPlanWeek::query()->where('manual_year', $year)->whereNotIn('id', $removedIds['ss_plan_week'])->exists();
    }

    /** @param Collection<int, Model> $rows */
    private function delete(string $type, Collection $rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        match ($type) {
            // Model deletes, so the hymn's media files and the account's tokens and roles go too.
            'hymn' => $rows->each(fn (Hymn $h) => $h->delete()),
            'user' => $rows->each(function (User $u) {
                $u->tokens()->delete();
                $u->forceDelete();
            }),
            default => SampleRecord::TYPES[$type]::query()->whereKey($rows->modelKeys())->delete(),
        };
    }

    /** @param Collection<int, Model> $rows @return list<int> */
    private function yearsOf(string $type, Collection $rows): array
    {
        return match ($type) {
            'devotional_entry', 'devotional_edition' => $rows->map(fn ($r) => (int) ($r->edition_year ?? $r->year))->all(),
            'ss_lesson', 'ss_plan_week', 'ss_manual' => $rows->map(fn ($r) => (int) ($r->manual_year ?? $r->year))->all(),
            default => [],
        };
    }

    /** Real members may have favourited or programmed sample hymns and lessons. */
    private function cleanReferences(array $hymnIds, array $lessonIds): void
    {
        Favourite::query()->where('favouritable_type', Favourite::TYPE_HYMN)->whereIn('favouritable_id', $hymnIds)->delete();
        Favourite::query()->where('favouritable_type', Favourite::TYPE_LESSON)->whereIn('favouritable_id', $lessonIds)->delete();

        if ($hymnIds === []) {
            return;
        }
        $removed = array_flip($hymnIds);
        Program::query()->where(function ($q) use ($hymnIds) {
            foreach ($hymnIds as $id) {
                $q->orWhereJsonContains('hymn_ids', $id);
            }
        })->each(function (Program $program) use ($removed) {
            // A newer updated_at makes devices take the server copy (last write wins).
            $program->forceFill([
                'hymn_ids' => array_values(array_filter($program->hymn_ids, fn ($id) => ! isset($removed[$id]))),
                'updated_at' => now(),
            ])->save();
        });
    }
}

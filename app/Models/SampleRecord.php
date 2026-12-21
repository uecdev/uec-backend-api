<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A row created by SampleContentSeeder. `uec:sample:remove` deletes only recorded rows.
 */
class SampleRecord extends Model
{
    public const UPDATED_AT = null;

    /** record_type => model class */
    public const TYPES = [
        'hymn' => Hymn::class,
        'devotional_edition' => DevotionalEdition::class,
        'devotional_entry' => DevotionalEntry::class,
        'ss_manual' => SsManual::class,
        'ss_lesson' => SsLesson::class,
        'ss_plan_week' => SsPlanWeek::class,
        'event' => Event::class,
        'branch' => Branch::class,
        'page' => Page::class,
        'user' => User::class,
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** @param iterable<int|string> $keys */
    public static function track(string $type, iterable $keys): void
    {
        $now = now();
        $rows = collect($keys)->map(fn ($key) => ['record_type' => $type, 'record_key' => (string) $key, 'created_at' => $now]);

        foreach ($rows->chunk(500) as $chunk) {
            static::query()->insertOrIgnore($chunk->values()->all());
        }
    }
}

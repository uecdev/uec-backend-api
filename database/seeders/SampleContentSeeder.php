<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\DevotionalEdition;
use App\Models\DevotionalEntry;
use App\Models\Event;
use App\Models\Favourite;
use App\Models\Hymn;
use App\Models\HymnCategory;
use App\Models\Page;
use App\Models\Program;
use App\Models\SampleRecord;
use App\Models\SsLesson;
use App\Models\SsManual;
use App\Models\SsPlanWeek;
use App\Models\User;
use App\Services\Content\ContentCache;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sample content for local development and demos, taken from docs/UEC-Designs:
 * hymns, a Daily Delight edition, a Sunday School manual with its lesson plan,
 * events, branches, content pages and one sample member.
 *
 *   php artisan db:seed --class=SampleContentSeeder
 *
 * Dated content uses the current year (content timezone). Rows that already exist are
 * left alone, so running it again is safe and never overwrites real content. Every row
 * it creates is recorded in sample_records, so `uec:sample:remove` can delete exactly those.
 *
 * Through db:seed it refuses to run in production. `uec:sample:seed --allow-production`
 * runs it there in content-only mode: no sample member and no placeholder pages.
 */
class SampleContentSeeder extends Seeder
{
    public const MEMBER_EMAIL = 'praise@example.com';

    public const MEMBER_PASSWORD = 'Password123';

    /** Set by uec:sample:seed --allow-production. */
    public bool $allowProduction = false;

    /** The sample member and the placeholder about/anthem/terms/privacy pages. Never in production. */
    public bool $withDemoExtras = true;

    private int $year;

    public function run(): void
    {
        if (app()->isProduction() && ! $this->allowProduction) {
            $this->command?->error('Sample content is for local and demo environments only; nothing was seeded. Use `php artisan uec:sample:seed --allow-production` for content without the sample account.');

            return;
        }
        $extras = $this->withDemoExtras && ! app()->isProduction();

        $this->year = (int) now(config('uec.timezone'))->year;

        $this->call([RolesAndPermissionsSeeder::class, ReferenceDataSeeder::class]);

        DB::transaction(function () use ($extras) {
            $this->hymns();
            $this->devotionals();
            $this->sundaySchool();
            $this->events();
            $this->branches();
            $this->pages($extras);
            if ($extras) {
                $this->member();
            }
        });

        $cache = app(ContentCache::class);
        $cache->forgetHymnCatalogue();
        $cache->rebuildDevotionalBundle($this->year);
        $cache->rebuildManualBundle($this->year);

        $this->command?->info($extras
            ? sprintf('Sample content ready for %d. Sample member: %s / %s', $this->year, self::MEMBER_EMAIL, self::MEMBER_PASSWORD)
            : sprintf('Sample content ready for %d (content only: no sample account or placeholder pages).', $this->year));
    }

    private function hymns(): void
    {
        $categories = HymnCategory::query()->pluck('id', 'slug');

        foreach ($this->data('hymns') as $number => $h) {
            $hymn = Hymn::query()->firstOrCreate(['number' => $number], [
                'title' => $h['title'],
                'first_line' => rtrim($h['stanzas'][0][1][0], ',;:'),
                'author' => $h['author'],
                'composer' => $h['composer'],
                'tune' => $h['tune'],
                'meter' => $h['meter'],
                'key' => $h['key'] ?? null,
                'tempo' => $h['tempo'] ?? null,
                'about' => $h['about'],
                'scripture_refs' => $h['scripture_refs'],
                'tags' => $h['tags'],
                'published_at' => now()->subDay(),
            ]);
            if (! $hymn->wasRecentlyCreated) {
                continue;
            }
            SampleRecord::track('hymn', [$hymn->id]);

            $hymn->categories()->sync($categories->only($h['categories'])->values()->all());

            $verse = 0;
            foreach ($h['stanzas'] as $position => [$type, $lines]) {
                $hymn->stanzas()->create([
                    'position' => $position + 1,
                    'type' => $type,
                    'number' => $type === 'verse' ? ++$verse : null,
                    'lines' => $lines,
                ]);
            }

            if (isset($h['solfa'])) {
                $hymn->solfa()->create(['format' => 'text'] + $h['solfa']);
            }
        }
    }

    private function devotionals(): void
    {
        $edition = DevotionalEdition::query()->firstOrCreate(['year' => $this->year], [
            'title' => "Daily Delight {$this->year}",
            'theme' => 'Keys to Good Success',
            'is_premium' => false,
            'published_at' => now()->subDay(),
        ]);
        if ($edition->wasRecentlyCreated) {
            SampleRecord::track('devotional_edition', [$edition->year]);
        }

        $readings = $this->data('devotionals');
        $taken = DevotionalEntry::query()->whereYear('date', $this->year)->pluck('date')
            ->map(fn ($d) => $d->toDateString())->flip();

        $created = [];
        foreach ($this->daysOfYear() as $i => $day) {
            $date = $day->toDateString();
            if ($taken->has($date)) {
                continue;
            }
            $created[] = DevotionalEntry::query()->create(['edition_year' => $this->year, 'date' => $date] + $readings[$i % count($readings)])->id;
        }
        SampleRecord::track('devotional_entry', $created);
    }

    private function sundaySchool(): void
    {
        $manual = SsManual::query()->firstOrCreate(['year' => $this->year], [
            'title' => "Sunday School Manual {$this->year}",
            'theme' => 'Exceeding Great Joy',
            'is_premium' => false,
            'published_at' => now()->subDay(),
        ]);
        if ($manual->wasRecentlyCreated) {
            SampleRecord::track('ss_manual', [$manual->year]);
        }

        $lessonIds = [];
        foreach ($this->data('lessons') as $number => $data) {
            $lesson = SsLesson::query()->firstOrCreate(['manual_year' => $this->year, 'number' => $number], $data);
            $lessonIds[$number] = $lesson->id;
            if ($lesson->wasRecentlyCreated) {
                SampleRecord::track('ss_lesson', [$lesson->id]);
            }
        }

        $plan = $this->data('plan');
        foreach ($this->sundays() as $i => $sunday) {
            $description = $plan[min($i, count($plan) - 1)];
            $lesson = preg_match('/^Lesson (\d+):/', $description, $m) ? ($lessonIds[(int) $m[1]] ?? null) : null;

            $week = SsPlanWeek::query()->firstOrCreate(['manual_year' => $this->year, 'date' => $sunday->toDateString()], [
                'week' => intdiv($sunday->day - 1, 7) + 1,
                'lesson_id' => $lesson,
                'description' => $description,
            ]);
            if ($week->wasRecentlyCreated) {
                SampleRecord::track('ss_plan_week', [$week->id]);
            }
        }
    }

    private function events(): void
    {
        $y = $this->year;
        $date = fn (int $month, int $day) => CarbonImmutable::create($y, $month, $day);
        $easter = $this->easter($y);

        $events = [
            ['New Year Thanksgiving', $date(1, 1), null, '10:00', 'thanksgiving', 'All UEC branches',
                'Begin the year with thanksgiving to God for His faithfulness. Every branch holds a thanksgiving service.'],
            ['Week of Prayer', $date(1, 5), $date(1, 11), null, 'prayer', 'All UEC branches',
                'A week of prayer and fasting for the Church, the nation and the year ahead. Prayer guides are shared through the branches.'],
            ["National Youth Convention {$y}", $date(1, 15), $date(1, 17), '09:00', 'youth', null,
                'Join thousands of United Evangelical Church youths across the nation for an impactful period of fellowship, transformation, and spiritual awakening. Accommodation and welfare provisions will be handled through regional coordinators.'],
            ['Workers Training Day', $date(2, 10), $date(2, 14), '09:00', 'training', null,
                'Training for Sunday School teachers, ushers, choir members and other church workers.'],
            ['Monthly Vigil', $date(2, 27), $date(3, 1), '22:00', 'prayer', 'All UEC branches',
                'An all-night service of worship, the Word and prayer.'],
            ['Good Friday Service', $easter->subDays(2), null, '09:00', 'easter', 'All UEC branches',
                'A service of reflection on the death of our Lord Jesus Christ.'],
            ['Easter Sunday Service', $easter, null, '08:00', 'easter', 'All UEC branches',
                'Celebrate the resurrection of our Lord Jesus Christ. *He is risen!*'],
            ['Women\'s Fellowship Conference', $date(5, 14), $date(5, 16), '10:00', 'women', null,
                'The annual national gathering of the Women\'s Fellowship for teaching, prayer and fellowship.'],
            ['Children\'s Day Service', $date(5, 27), null, '10:00', 'children', 'All UEC branches',
                'A special service led by the children of the Church.'],
            ['Men\'s Fellowship Retreat', $date(7, 9), $date(7, 11), '16:00', 'men', null,
                'A retreat for the men of the Church: Bible study, prayer and practical teaching on leadership at home and in church.'],
            ['Annual General Conference', $date(8, 19), $date(8, 23), '09:00', 'conference', 'Church Headquarters',
                'The yearly conference of delegates from every district and branch.'],
            ['National Day of Prayer', $date(10, 1), null, '07:00', 'prayer', 'All UEC branches',
                'Prayer for the nation on Independence Day.'],
            ['Harvest Thanksgiving', $date(10, 1)->lastOfMonth(CarbonInterface::SUNDAY), null, '09:00', 'thanksgiving', 'All UEC branches',
                'Bring your harvest offering and give thanks to God for the year\'s blessings.'],
            ['Christmas Carol Service', $date(12, 20), null, '18:00', 'christmas', 'All UEC branches',
                'An evening of carols and Scripture readings celebrating the birth of Christ.'],
            ['Christmas Day Service', $date(12, 25), null, '09:00', 'christmas', 'All UEC branches',
                'Unto us a child is born. Celebrate Christmas with your branch.'],
            ['Watch-night Service', $date(12, 31), $date(12, 31)->addDay(), '22:00', 'prayer', 'All UEC branches',
                'Cross over into the new year in worship and prayer.'],
        ];

        foreach ($events as [$title, $start, $end, $time, $category, $location, $description]) {
            $event = Event::query()->firstOrCreate(['title' => $title, 'start_date' => $start->toDateString()], [
                'end_date' => $end?->toDateString(),
                'start_time' => $time,
                'category' => $category,
                'location' => $location,
                'description' => $description,
                'published_at' => now()->subDay(),
            ]);
            if ($event->wasRecentlyCreated) {
                SampleRecord::track('event', [$event->id]);
            }
        }
    }

    /** From the "Find a UEC Branch" design. */
    private function branches(): void
    {
        $branches = [
            ['Abayi', 'Nwaigwe/Igwebuike Road, Abayi', 'Aba', 'Abia State'],
            ['Abule-Egba', '9 Thompson Street, Abule-Egba', 'Lagos', 'Lagos State'],
            ['Apapa', '35 Ohikere Street, via Wilmer Bus Stop, Kirikiri Road, Olodi-Apapa', 'Lagos', 'Lagos State'],
            ['Choba', 'Choba', 'Port Harcourt', 'Rivers State'],
            ['Diobu', '16 Sabagreia Street, Mile 1, Diobu', 'Port Harcourt', 'Rivers State'],
            ['Elelenwo', 'Odani New Layout Rd / Odani Ompadec Road, Elelenwo', 'Port Harcourt', 'Rivers State'],
            ['Fimeama', 'Fimeama, Abuloma', 'Port Harcourt', 'Rivers State'],
        ];

        foreach ($branches as [$name, $address, $city, $state]) {
            $branch = Branch::query()->firstOrCreate(['name' => $name, 'address' => $address], [
                'city' => $city,
                'state' => $state,
                'is_active' => true,
            ]);
            if ($branch->wasRecentlyCreated) {
                SampleRecord::track('branch', [$branch->id]);
            }
        }
    }

    /** The doctrine text comes from the design; the other pages are placeholders (demo extras only). */
    private function pages(bool $extras): void
    {
        $pages = [
            'doctrine' => ['UEC Doctrine', 'The doctrine of the United Evangelical Church are and shall be that the United Evangelical Church affirms its faith in the supreme authority and sufficiency of the Holy Scripture as the word of God; the eternal oneness in the Godhead of the Father, the Son and the Holy Spirit; the love of God to the world manifested in the gift of His Son; the virgin birth of the Lord Jesus Christ; His sinless life; His atoning death; His bodily resurrection; His ascension and His coming again; man\'s fall, alienation, spiritual death, and eternal punishment; the necessity of repentance, and redemption from sin through the propitiatory sacrifice of the Lord Jesus Christ; justification by faith alone; the necessity of the direct work of the Holy Spirit to impart and sustain spiritual life; the essential unity of all who believe in the Lord Jesus Christ; and the obligation resting on those who bear His name to afford evidence of their discipleship by a life of obedience to His commands.'],
            'about' => ['About UEC', "**Sample text: replace before launch.**\n\nThe United Evangelical Church is a family of believers committed to the Word of God, prayer and the proclamation of the gospel of Jesus Christ.\n\nThis app brings the UEC Hymnal, the Daily Delight devotional, the Sunday School manual, the Bible and the national calendar of events together in one place."],
            'anthem' => ['UEC Anthem', '**Sample text: replace with the official UEC anthem.**'],
            'terms' => ['Terms of Use', "**Sample text: replace with the approved terms of use before launch.**\n\nBy using this app you agree to use it for personal, non-commercial purposes."],
            'privacy' => ['Privacy Policy', "**Sample text: replace with the approved privacy policy before launch.**\n\nWe collect only the information needed to run your account, sync your favourites and process subscriptions."],
        ];

        if (! $extras) {
            $pages = array_intersect_key($pages, ['doctrine' => true]);
        }

        foreach ($pages as $slug => [$title, $body]) {
            $page = Page::query()->firstOrCreate(['slug' => $slug], ['title' => $title, 'body' => $body, 'published_at' => now()->subDay()]);
            if ($page->wasRecentlyCreated) {
                SampleRecord::track('page', [$page->slug]);
            }
        }
    }

    /** "Praise" from the logged-in dashboard design, with favourites, a program and reading progress. */
    private function member(): void
    {
        $member = User::query()->firstOrCreate(['email' => self::MEMBER_EMAIL], [
            'name' => 'Praise',
            'phone' => '+2348000000001',
            'password' => self::MEMBER_PASSWORD,
            'email_verified_at' => now(),
            'phone_verified_at' => now(),
            'locale' => 'en',
        ]);
        if (! $member->wasRecentlyCreated) {
            return;
        }
        SampleRecord::track('user', [$member->id]);
        $member->assignRole('member');

        $hymns = Hymn::query()->pluck('id', 'number');
        $lessons = SsLesson::query()->where('manual_year', $this->year)->pluck('id', 'number');
        $now = now();

        $favourites = collect([1, 12, 20])->map(fn ($n) => [Favourite::TYPE_HYMN, $hymns[$n]])
            ->merge(collect([1, 4])->map(fn ($n) => [Favourite::TYPE_LESSON, $lessons[$n]]))
            ->map(fn ($f) => ['user_id' => $member->id, 'favouritable_type' => $f[0], 'favouritable_id' => $f[1], 'created_at' => $now])
            ->all();
        Favourite::query()->insertOrIgnore($favourites);

        $nextSunday = now(config('uec.timezone'))->next(CarbonInterface::SUNDAY);
        Program::query()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $member->id,
            'name' => 'Sunday Service',
            'date' => $nextSunday->toDateString(),
            'hymn_ids' => collect([1, 12, 8, 20])->map(fn ($n) => $hymns[$n])->all(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $start = CarbonImmutable::create($this->year, 1, 1);
        DB::table('devotional_reads')->insertOrIgnore(collect(range(0, 6))->map(fn ($d) => [
            'user_id' => $member->id,
            'entry_date' => $start->addDays($d)->toDateString(),
            'read_at' => $start->addDays($d)->setTime(7, 0),
        ])->all());
    }

    /** @return array<int|string, mixed> */
    private function data(string $name): array
    {
        return require database_path("sample/{$name}.php");
    }

    /** @return list<CarbonImmutable> */
    private function daysOfYear(): array
    {
        $days = [];
        for ($d = CarbonImmutable::create($this->year, 1, 1); $d->year === $this->year; $d = $d->addDay()) {
            $days[] = $d;
        }

        return $days;
    }

    /** @return list<CarbonImmutable> */
    private function sundays(): array
    {
        $first = CarbonImmutable::create($this->year, 1, 1);
        $sundays = [];
        for ($d = $first->isSunday() ? $first : $first->next(CarbonInterface::SUNDAY); $d->year === $this->year; $d = $d->addWeek()) {
            $sundays[] = $d;
        }

        return $sundays;
    }

    /** Western Easter Sunday (anonymous Gregorian algorithm), without the calendar extension. */
    private function easter(int $y): CarbonImmutable
    {
        $a = $y % 19;
        $b = intdiv($y, 100);
        $c = $y % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $n = $h + $l - 7 * $m + 114;

        return CarbonImmutable::create($y, intdiv($n, 31), $n % 31 + 1);
    }
}

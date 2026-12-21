<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\DevotionalEdition;
use App\Models\DevotionalEntry;
use App\Models\Event;
use App\Models\Favourite;
use App\Models\Hymn;
use App\Models\Page;
use App\Models\Program;
use App\Models\SampleRecord;
use App\Models\SsLesson;
use App\Models\SsManual;
use App\Models\SsPlanWeek;
use App\Models\User;
use Database\Seeders\SampleContentSeeder;
use Illuminate\Support\Str;
use Tests\TestCase;

class SampleContentSeederTest extends TestCase
{
    public function test_sample_content_is_served_by_the_api(): void
    {
        $this->seed(SampleContentSeeder::class);
        $tz = config('uec.timezone');
        $year = (int) now($tz)->year;

        $this->getJson('/api/v1/hymns')->assertOk()->assertJsonCount(24, 'data.hymns')
            ->assertJsonPath('data.hymns.0.title', 'Holy, Holy, Holy')
            ->assertJsonPath('data.hymns.0.categories', ['praise', 'morning']);

        $hymn = Hymn::query()->where('number', 12)->firstOrFail();
        $this->getJson("/api/v1/hymns/{$hymn->id}")->assertOk()
            ->assertJsonPath('data.title', 'Glory Be to God the Father')
            ->assertJsonPath('data.tune', 'REGENT SQUARE')
            ->assertJsonPath('data.stanzas.1.type', 'chorus')
            ->assertJsonPath('data.stanzas.2.number', 2)
            ->assertJsonPath('data.has_solfa', true);

        $this->assertSame(now($tz)->endOfYear()->dayOfYear, DevotionalEntry::query()->where('edition_year', $year)->count());
        $this->getJson("/api/v1/devotionals/entries/{$year}-01-01")->assertOk()
            ->assertJsonPath('data.title', 'Keys to Notable and Undeniable Good Successes')
            ->assertJsonPath('data.memory_verse.reference', 'Psalm 119:11');
        $this->getJson('/api/v1/devotionals/entries/'.now($tz)->toDateString())->assertOk();

        $sundays = SsPlanWeek::query()->where('manual_year', $year)->count();
        $this->assertContains($sundays, [52, 53]);
        $this->getJson("/api/v1/sunday-school/manuals/{$year}")->assertOk()
            ->assertJsonCount(17, 'data.lessons')
            ->assertJsonPath('data.plan.0.lesson_id', null)
            ->assertJsonPath('data.plan.1.lesson_number', 1);
        $lesson = SsLesson::query()->where(['manual_year' => $year, 'number' => 1])->firstOrFail();
        $this->getJson("/api/v1/sunday-school/lessons/{$lesson->id}")->assertOk()
            ->assertJsonCount(5, 'data.outline')
            ->assertJsonCount(3, 'data.revision_questions');

        $this->getJson("/api/v1/events?year={$year}")->assertOk()->assertJsonCount(16, 'data');
        $this->getJson('/api/v1/branches?q=port%20harcourt')->assertOk()->assertJsonPath('meta.total', 4);
        $this->getJson('/api/v1/pages/doctrine')->assertOk()->assertJsonPath('data.title', 'UEC Doctrine');

        // The sample member can sign in and has synced data.
        $login = $this->postJson('/api/v1/auth/login', [
            'channel' => 'email', 'identifier' => SampleContentSeeder::MEMBER_EMAIL,
            'password' => SampleContentSeeder::MEMBER_PASSWORD, 'device_name' => 'test',
        ])->assertOk();
        $auth = ['Authorization' => 'Bearer '.$login->json('data.tokens.access_token')];
        $this->getJson('/api/v1/me/favourites', $auth)->assertOk()
            ->assertJsonCount(3, 'data.hymn_ids')->assertJsonCount(2, 'data.lesson_ids');
        $this->getJson('/api/v1/me/programs', $auth)->assertOk()
            ->assertJsonPath('data.0.name', 'Sunday Service')->assertJsonCount(4, 'data.0.hymn_ids');
    }

    public function test_running_again_changes_nothing_and_keeps_edits(): void
    {
        $this->seed(SampleContentSeeder::class);
        Hymn::query()->where('number', 1)->update(['title' => 'Edited by an admin']);
        $counts = $this->counts();

        $this->seed(SampleContentSeeder::class);

        $this->assertSame($counts, $this->counts());
        $this->assertSame('Edited by an admin', Hymn::query()->where('number', 1)->value('title'));
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        // --force skips db:seed's own production prompt, so only the seeder's guard is tested.
        $this->artisan('db:seed', ['--class' => SampleContentSeeder::class, '--force' => true])
            ->expectsOutputToContain('nothing was seeded')
            ->assertSuccessful();

        $this->assertSame(0, Hymn::query()->count());
        $this->assertNull(User::query()->where('email', SampleContentSeeder::MEMBER_EMAIL)->first());
    }

    public function test_production_needs_allow_production_and_gets_content_only(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('uec:sample:seed')->expectsOutputToContain('--allow-production')->assertFailed();
        $this->assertSame(0, Hymn::query()->count());

        $this->artisan('uec:sample:seed', ['--allow-production' => true])
            ->expectsConfirmation('Add sample content to production?', 'no')
            ->expectsOutputToContain('Nothing was seeded')
            ->assertSuccessful();
        $this->assertSame(0, Hymn::query()->count());

        $this->artisan('uec:sample:seed', ['--allow-production' => true, '--force' => true])->assertSuccessful();

        $this->assertSame(24, Hymn::query()->count());
        $this->assertSame(16, Event::query()->count());
        $this->assertNull(User::query()->where('email', SampleContentSeeder::MEMBER_EMAIL)->first());
        $this->assertSame(['doctrine'], Page::query()->pluck('slug')->all());
        $this->assertSame(0, SampleRecord::query()->where('record_type', 'user')->count());
        $this->assertTrue(AuditLog::query()->where('action', 'sample_content.seeded')->where('properties->content_only', true)->exists());
    }

    public function test_remove_deletes_only_sample_rows_and_keeps_edited_ones(): void
    {
        $year = (int) now(config('uec.timezone'))->year;
        $realHymn = Hymn::factory()->create(['number' => 100]);
        Event::factory()->create(['title' => 'Real synod']);
        Page::query()->create(['slug' => 'terms', 'title' => 'Real terms', 'body' => 'Approved.', 'published_at' => now()]);

        $this->seed(SampleContentSeeder::class);
        $this->assertSame('Real terms', Page::query()->find('terms')->title); // never overwritten

        $sample = Hymn::query()->whereIn('number', [1, 2, 3])->pluck('id', 'number');
        $member = $this->member();
        Favourite::query()->insert([
            ['user_id' => $member->id, 'favouritable_type' => Favourite::TYPE_HYMN, 'favouritable_id' => $sample[2], 'created_at' => now()],
            ['user_id' => $member->id, 'favouritable_type' => Favourite::TYPE_HYMN, 'favouritable_id' => $realHymn->id, 'created_at' => now()],
        ]);
        $program = Program::query()->create([
            'id' => (string) Str::uuid(), 'user_id' => $member->id, 'name' => 'Real service',
            'hymn_ids' => [$sample[3], $realHymn->id], 'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
        ]);

        // The content team edits sample hymn 1 later: it may be real content now.
        $this->travel(5)->minutes();
        Hymn::query()->whereKey($sample[1])->first()->update(['title' => 'Holy, Holy, Holy (approved)']);

        $this->artisan('uec:sample:remove', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(25, Hymn::query()->count()); // dry run changes nothing (24 sample + 1 real)

        $this->artisan('uec:sample:remove')->expectsOutputToContain('Kept 1')->assertSuccessful();

        $this->assertEqualsCanonicalizing([1, 100], Hymn::query()->pluck('number')->all());
        $this->assertSame(['Real synod'], Event::query()->pluck('title')->all());
        $this->assertSame(0, Branch::query()->count());
        $this->assertSame(['terms'], Page::query()->pluck('slug')->all());
        $this->assertSame(0, DevotionalEntry::query()->count());
        $this->assertNull(DevotionalEdition::query()->find($year));
        $this->assertNull(SsManual::query()->find($year));
        $this->assertSame(0, SsLesson::query()->count() + SsPlanWeek::query()->count());
        $this->assertNull(User::withTrashed()->where('email', SampleContentSeeder::MEMBER_EMAIL)->first());

        // References from real members to removed hymns are cleaned up.
        $this->assertSame([$realHymn->id], Favourite::query()->where('user_id', $member->id)->pluck('favouritable_id')->all());
        $program->refresh();
        $this->assertSame([$realHymn->id], $program->hymn_ids);
        $this->assertTrue($program->updated_at->isToday());
        $this->assertTrue(AuditLog::query()->where('action', 'sample_content.removed')->exists());

        // Only the edited hymn is still tracked, and --include-edited removes it.
        $this->assertSame(['hymn'], SampleRecord::query()->pluck('record_type')->all());
        $this->artisan('uec:sample:remove', ['--include-edited' => true])->assertSuccessful();
        $this->assertSame([100], Hymn::query()->pluck('number')->all());
        $this->assertSame(0, SampleRecord::query()->count());
        $this->artisan('uec:sample:remove')->expectsOutputToContain('No sample content to remove')->assertSuccessful();
    }

    public function test_a_manual_holding_real_lessons_is_kept(): void
    {
        $year = (int) now(config('uec.timezone'))->year;
        $this->seed(SampleContentSeeder::class);
        SsLesson::factory()->create(['manual_year' => $year, 'number' => 18, 'title' => 'A real lesson']);

        $this->artisan('uec:sample:remove')->assertSuccessful();

        $this->assertNotNull(SsManual::query()->find($year));
        $this->assertSame(['A real lesson'], SsLesson::query()->pluck('title')->all());
        $this->assertSame(1, SampleRecord::query()->where('record_type', 'ss_manual')->count()); // removable later
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return [
            'hymns' => Hymn::query()->count(),
            'entries' => DevotionalEntry::query()->count(),
            'lessons' => SsLesson::query()->count(),
            'plan' => SsPlanWeek::query()->count(),
            'events' => Event::query()->count(),
            'branches' => Branch::query()->count(),
            'pages' => Page::query()->count(),
            'users' => User::query()->count(),
        ];
    }
}

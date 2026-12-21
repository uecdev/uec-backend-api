<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DevotionalEntry;
use App\Models\Event;
use App\Models\Hymn;
use App\Models\Page;
use App\Models\SsLesson;
use App\Models\SsPlanWeek;
use App\Models\User;
use Database\Seeders\SampleContentSeeder;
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

<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Features\GroupEvent\Actions\CreateEventComment;
use App\Features\Priv8Lunch\Lunch;
use App\Features\Priv8Lunch\LunchAccess;
use App\Features\Priv8Lunch\LunchDay;
use App\Features\Priv8Lunch\LunchDraw;
use App\Features\Priv8Lunch\LunchSeat;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\ShapesAudience;
use Tests\TestCase;

/** ランチランダマイザー（App\Features\Priv8Lunch）: 声をかける → 「ランチ参加！」→ 締め切り → 組と時刻 */
class LunchTest extends TestCase
{
    use RefreshDatabase;
    use ShapesAudience;

    private Member $owner;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Tokyo', 'priv8.lunch' => true]);
        $this->clock('09:00');
        $this->owner = Member::factory()->create(['name' => 'ボス', 'admin_granted_at' => now()]);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $this->assertSame('done', $this->setUpLunch()['outcome']);
        $this->group = Group::query()->where('name', 'ランチ')->sole();
    }

    private function clock(string $time, string $day = '2027-01-04'): void
    {
        $this->travelTo(now()->parse("$day $time", 'Asia/Tokyo'));
    }

    /** @return array<string, mixed> */
    private function setUpLunch(array $spec = [], ?Member $by = null): array
    {
        Artisan::call('priv8:kit:make', ['kind' => 'lunch', 'spec' => json_encode(['title' => 'ランチランダマイザー'] + $spec), '--by' => (string) ($by ?? $this->owner)->getKey(), '--actor' => 'ai-manager', '--json' => true]);

        return json_decode(Artisan::output(), true)['results'][0];
    }

    private function worker(string $name, bool $inGroup = true): Member
    {
        $member = Member::factory()->create(['name' => $name]);
        if ($inGroup) {
            GroupMember::query()->create(['group_id' => $this->group->id, 'member_id' => $member->getKey(), 'role' => GroupRole::Member]);
        }

        return $member;
    }

    private function say(Member $member, string $words): void
    {
        app(CreateEventComment::class)($member, GroupEvent::query()->sole(), $words);
    }

    public function test_the_whole_day(): void
    {
        $people = array_map(fn (int $i): Member => $this->worker("社員$i"), range(1, 9));
        $lunch = app(Lunch::class);
        $this->clock('10:59');
        $lunch->tick();
        $this->assertSame(0, LunchDay::query()->count());

        $this->clock('11:00');
        $lunch->tick();
        $lunch->tick();
        $day = LunchDay::query()->sole();
        $this->assertSame(Lunch::BOT, $day->event->member->name);
        $this->assertSame(1, $people[0]->notifications()->count());

        foreach ($people as $member) {
            $this->say($member, 'ランチ参加！');
        }
        $this->say($people[8], 'やっぱり参加できない');
        $this->actingAs($people[0])->get('/lunch')->assertOk()->assertInertia(fn ($page) => $page->where('day.joined', true)->has('day.people', 8)->where('day.canJoin', true));

        $this->clock('11:35');
        $lunch->tick();
        $lunch->tick();
        $seats = LunchSeat::query()->get();
        $this->assertCount(8, $seats);
        $this->assertSame([4, 4], $seats->countBy('party')->values()->all());
        $this->assertSame(['12:00', '12:15'], $seats->sortBy('party')->map(fn (LunchSeat $s): string => $s->leaves_at->timezone('Asia/Tokyo')->format('H:i'))->unique()->values()->all());
        $said = $day->event->comments()->latest('id')->first();
        $this->assertSame(Lunch::BOT, $said->member->name);
        $this->assertStringContainsString('B グループ（12:15 に出発）', $said->body);
        $this->assertSame(2, $people[0]->notifications()->count());
        $this->assertSame(1, $people[8]->notifications()->count());

        // くじのあとの「遅れます」は、いつもどおり届く
        $this->say($people[1], '5 分遅れます');
        $this->assertSame(3, $people[0]->notifications()->count());

        // 締め切ったあとの「参加」は、引き直さずに断る
        $this->say($people[8], 'ランチ参加！');
        $this->assertFalse($day->event->fresh()->isParticipant($people[8]));
        $this->assertStringContainsString('もう引いてしまいました', $day->event->comments()->latest('id')->first()->body);
        $this->actingAs($people[8])->post("/lunch/{$day->id}/answer", ['joining' => true])->assertSessionHasErrors('joining');
        $this->actingAs($people[0])->get("/lunch/{$day->id}")->assertInertia(fn ($page) => $page->has('day.parties', 2)->has('day.fresh', 3));
    }

    public function test_the_button_writes_the_members_own_words(): void
    {
        $member = $this->worker('田村');
        $this->clock('11:05');
        app(Lunch::class)->tick();
        $day = LunchDay::query()->sole();
        $this->actingAs($member)->post("/lunch/{$day->id}/answer", ['joining' => true])->assertRedirect("/lunch/{$day->id}");
        $this->assertTrue($day->event->isParticipant($member));
        $this->assertSame('ランチ参加！', $day->event->comments()->sole()->body);
        $this->post("/lunch/{$day->id}/answer", ['joining' => false]);
        $this->assertFalse($day->event->fresh()->isParticipant($member));
    }

    public function test_weekends_and_days_nobody_comes_leave_nothing_behind(): void
    {
        $this->clock('11:05', '2027-01-03');
        app(Lunch::class)->tick();
        $this->assertSame(0, LunchDay::query()->count());
        $this->clock('11:05');
        app(Lunch::class)->tick();
        $this->clock('11:40');
        app(Lunch::class)->tick();
        $this->assertSame(0, GroupEvent::query()->count());
        $this->assertNotNull(LunchDay::query()->sole()->drawn_at);
        // 11:35 を過ぎてから起きた日は、声をかけない
        $this->clock('13:00', '2027-01-05');
        app(Lunch::class)->tick();
        $this->assertSame(1, LunchDay::query()->count());
    }

    public function test_only_the_group_sees_it_and_blocked_names_stay_hidden(): void
    {
        [$a, $b, $out] = [$this->worker('相川'), $this->worker('別府'), $this->worker('外の人', false)];
        $this->block($a, $b);
        $this->clock('11:05');
        app(Lunch::class)->tick();
        $this->say($a, 'ランチ参加！');
        $this->say($b, '行きます！');
        $day = LunchDay::query()->sole();
        $this->get("/lunch/{$day->id}")->assertRedirect();
        $this->actingAs($out)->get("/lunch/{$day->id}")->assertNotFound();
        $this->actingAs($out)->post("/lunch/{$day->id}/answer", ['joining' => true])->assertNotFound();
        $this->actingAs($b)->get("/lunch/{$day->id}")->assertOk()->assertDontSee('相川')->assertInertia(fn ($page) => $page->where('day.people.0', null));
    }

    public function test_only_an_administrator_starts_it_and_times_must_be_in_order(): void
    {
        $this->assertSame('refused', $this->setUpLunch([], $this->worker('田村'))['outcome']);
        $this->assertSame('refused', $this->setUpLunch(['close' => '10:00'])['outcome']);
        $this->assertSame('done', $this->setUpLunch(['call' => '10:30'])['outcome']);
        $this->assertSame('10:30', app(Lunch::class)->settings()['call']);
        $this->assertSame(1, Group::query()->where('name', 'ランチ')->count());
        $this->assertSame(1, Member::query()->where('name', Lunch::BOT)->count());
    }

    public function test_the_draw_avoids_the_people_of_yesterday_and_keeps_blocks_apart(): void
    {
        $past = [];
        foreach ([[1, 2], [3, 4], [5, 6], [7, 8]] as [$a, $b]) {
            $past[LunchDraw::pair($a, $b)] = 10;
        }
        $parties = LunchDraw::parties(range(1, 8), $past, ['1-3']);
        $this->assertSame(range(1, 8), collect($parties)->flatten()->sort()->values()->all());
        foreach ($parties as $party) {
            foreach ([[1, 2], [3, 4], [5, 6], [7, 8], [1, 3]] as $pair) {
                $this->assertCount(1, array_intersect($pair, $party), json_encode($parties));
            }
        }
        $this->assertSame([[7]], LunchDraw::parties([7]));
    }

    public function test_an_administrator_starts_changes_and_stops_it_on_its_own_page(): void
    {
        $this->actingAs($this->owner)->get('/lunch')->assertInertia(fn ($page) => $page->component('priv8/lunch/show')->where('times.call', '11:00')->where('priv8Lunch', true));
        $this->post('/lunch/settings', ['call' => '12:00', 'close' => '11:00', 'first' => '12:00'])->assertSessionHasErrors('times');
        $this->post('/lunch/settings', ['call' => '10:00', 'close' => '11:00', 'first' => '12:30'])->assertRedirect('/lunch');
        $this->assertSame('10:00', app(Lunch::class)->settings()['call']);

        // 声をかけたあとにやめた日は、とりやめを知らせ、くじは引かない
        $this->clock('10:05');
        app(Lunch::class)->tick();
        $member = $this->worker('田村');
        $this->say($member, 'ランチ参加！');
        $this->post('/lunch/stop')->assertRedirect('/lunch');
        $this->assertStringContainsString('とりやめ', GroupEvent::query()->sole()->comments()->latest('id')->first()->body);
        $this->clock('11:05');
        app(Lunch::class)->tick();
        $this->assertSame(0, LunchSeat::query()->count());
        $this->actingAs($member)->get('/lunch')->assertNotFound();
        $this->assertFalse(LunchAccess::showEntry($member));

        // また始めると、同じ部屋・同じ時刻で続く
        $this->actingAs($this->owner)->get('/lunch')->assertInertia(fn ($page) => $page->component('priv8/lunch/start')->where('times.first', '12:30'));
        $this->post('/lunch/settings', ['call' => '10:00', 'close' => '11:00', 'first' => '12:30']);
        $this->assertSame($this->group->id, app(Lunch::class)->settings()['group']);
        $this->assertSame(1, Group::query()->where('name', 'ランチ')->count());
    }

    public function test_members_cannot_change_it_and_the_manager_can_stop_it(): void
    {
        $member = $this->worker('田村');
        $this->actingAs($member)->get('/lunch')->assertInertia(fn ($page) => $page->where('times', null));
        $this->post('/lunch/settings', ['call' => '10:00'])->assertNotFound();
        $this->post('/lunch/stop')->assertNotFound();
        $this->assertSame('refused', $this->setUpLunch(['stop' => true], $member)['outcome']);
        $this->assertNotNull(app(Lunch::class)->settings());
        $this->assertSame('done', $this->setUpLunch(['stop' => true])['outcome']);
        $this->assertNull(app(Lunch::class)->settings());
    }

    public function test_switched_off_it_does_nothing_at_all(): void
    {
        $this->clock('11:05');
        app(Lunch::class)->tick();
        $day = LunchDay::query()->sole();
        config(['priv8.lunch' => false]);
        $member = $this->worker('田村');
        $this->say($member, 'ランチ参加！');
        $this->assertFalse($day->event->fresh()->isParticipant($member));
        $this->clock('11:40');
        app(Lunch::class)->tick();
        $this->assertNull($day->fresh()->drawn_at);
        $this->actingAs($this->owner)->get('/lunch')->assertNotFound();
        $this->get("/lunch/{$day->id}")->assertNotFound();
        $this->post('/lunch/settings', ['call' => '10:00'])->assertNotFound();
        $this->assertSame('refused', $this->setUpLunch()['outcome']);
    }
}

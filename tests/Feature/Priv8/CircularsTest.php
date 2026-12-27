<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Features\Priv8Circulars\Circular;
use App\Features\Priv8Circulars\CircularNotice;
use App\Features\Priv8Circulars\Circulars;
use App\Features\Priv8Kit\KitSources;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: 回覧板（App\Features\Priv8Circulars、/circulars） */
class CircularsTest extends TestCase
{
    use RefreshDatabase;

    private Member $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.circulars' => true]);
        Notification::fake();
        $this->admin = Member::factory()->create(['admin_granted_at' => now()]);
    }

    private function group(Member $chief, Member ...$members): Group
    {
        $group = Group::factory()->create();
        foreach ([$chief, ...$members] as $i => $member) {
            $group->members()->forceCreate(['group_id' => $group->id, 'member_id' => $member->id, 'role' => $i === 0 ? GroupRole::Admin : GroupRole::Member]);
        }

        return $group;
    }

    /** @return array<string, mixed>|null */
    private function people(Member $as, Circular $circular): ?array
    {
        $people = null;
        $this->actingAs($as)->get($circular->url())->assertOk()->assertInertia(function (AssertableInertia $page) use (&$people): void {
            $people = $page->toArray()['props']['people'];
        });

        return $people;
    }

    public function test_it_is_absent_while_the_setting_is_off(): void
    {
        $circular = Circulars::send($this->admin, '題', '本文', null);
        config(['priv8.circulars' => false]);
        $this->actingAs($this->admin)->get('/circulars')->assertNotFound();
        $this->get($circular->url())->assertNotFound();
        $this->post('/circulars', ['title' => 'a', 'body' => 'b'])->assertNotFound();
        $this->assertArrayNotHasKey('circular', KitSources::enabled());
    }

    public function test_everyone_is_told_and_the_sender_sees_who_has_not_looked_yet(): void
    {
        [$sakura, $ken] = Member::factory()->count(2)->create();
        $stopped = Member::factory()->create(['is_login_rejected' => true]);
        $ai = Member::factory()->aiAccount($this->admin)->create();

        $this->actingAs($this->admin)->post('/circulars', ['title' => '断水のお知らせ', 'body' => '土曜の 10 時から', 'groupId' => null])->assertRedirect();
        $circular = Circular::query()->sole();
        Notification::assertSentTo([$sakura, $ken], CircularNotice::class);
        Notification::assertNotSentTo([$this->admin, $stopped, $ai], CircularNotice::class);
        $this->assertSame(1, Circulars::waitingFor($sakura));

        $this->actingAs($sakura)->post($circular->url().'/seen')->assertRedirect($circular->url());
        $this->post($circular->url().'/seen')->assertRedirect(); // 二度押しても同じ
        $this->assertSame(0, Circulars::waitingFor($sakura));

        $people = $this->people($this->admin, $circular);
        $this->assertSame([$ken->id], array_column($people['waiting'], 'id'));
        $this->assertSame([$sakura->id], array_column($people['seen'], 'id'));

        // ほかの人には、だれが見たかを渡さない
        $this->assertNull($this->people($ken, $circular));
        $this->actingAs($ken)->post($circular->url().'/remind')->assertForbidden();
        $this->post($circular->url().'/delete')->assertForbidden();
    }

    public function test_the_reminder_goes_only_to_those_who_have_not_looked_and_not_twice_a_day(): void
    {
        [$sakura, $ken] = Member::factory()->count(2)->create();
        $circular = Circulars::send($this->admin, '題', '本文', null);
        Circulars::seen($sakura, $circular);

        $this->actingAs($this->admin)->post($circular->url().'/remind')->assertRedirect();
        $this->post($circular->url().'/remind')->assertRedirect();
        Notification::assertSentToTimes($sakura, CircularNotice::class, 1);
        Notification::assertSentToTimes($ken, CircularNotice::class, 2);

        $this->travel(21)->hours();
        $this->post($circular->url().'/remind');
        Notification::assertSentToTimes($ken, CircularNotice::class, 3);
        // 届ける時に、もう見ていれば出さない
        $notice = new CircularNotice($circular->refresh(), CircularNotice::REMINDER);
        $this->assertSame([false, true], [$notice->shouldSend($sakura, 'database'), $notice->shouldSend($ken, 'database')]);
    }

    public function test_only_the_admin_sends_to_everyone_and_only_those_running_a_group_to_the_group(): void
    {
        [$chief, $member, $outsider] = Member::factory()->count(3)->create();
        $group = $this->group($chief, $member);
        $send = fn (Member $as, ?int $groupId) => $this->actingAs($as)->post('/circulars', ['title' => 't', 'body' => 'b', 'groupId' => $groupId]);

        $send($chief, null)->assertForbidden();
        $send($member, $group->id)->assertSessionHasErrors('groupId');
        $send($outsider, $group->id)->assertSessionHasErrors('groupId');
        $this->assertSame(0, Circular::query()->count());
        $send($chief, $group->id)->assertRedirect();

        $circular = Circular::query()->sole();
        Notification::assertSentTo($member, CircularNotice::class);
        Notification::assertNotSentTo([$outsider, $this->admin], CircularNotice::class);
    }

    public function test_a_group_circular_is_invisible_outside_the_group_even_to_the_site_admin(): void
    {
        [$chief, $member, $outsider] = Member::factory()->count(3)->create();
        $group = $this->group($chief, $member);
        $circular = Circulars::send($chief, '内輪の話', '本文', $group);

        foreach ([$outsider, $this->admin] as $other) {
            $this->actingAs($other)->get($circular->url())->assertNotFound();
            $this->post($circular->url().'/seen')->assertNotFound();
            $this->post($circular->url().'/delete')->assertNotFound();
            $this->get('/circulars')->assertInertia(fn (AssertableInertia $page) => $page->where('circulars', []));
            $this->assertNull(KitSources::cards($other, [$circular->url()])[$circular->url()]);
        }
        $this->assertSame('内輪の話', KitSources::cards($member, [$circular->url()])[$circular->url()]?->title);

        // 抜けた人は待たない。本人にも、もう見えない
        $this->assertCount(1, $this->people($chief, $circular)['waiting']);
        $group->members()->where('member_id', $member->id)->delete();
        $this->assertSame([], $this->people($chief, $circular)['waiting']);
        $this->assertSame(0, Circulars::waitingFor($member));
        $this->actingAs($member)->get($circular->url())->assertNotFound();
        $group->delete();
        $this->assertSame(0, Circular::query()->count());
    }

    public function test_someone_who_came_later_reads_it_but_is_not_waited_for(): void
    {
        $circular = Circulars::send($this->admin, '題', '本文', null);
        $later = Member::factory()->create();
        $this->actingAs($later)->get($circular->url())->assertInertia(fn (AssertableInertia $page) => $page->where('circular.mine', null)->where('people', null));
        $this->post($circular->url().'/seen');
        $this->assertSame(0, $circular->recipients()->count());
    }

    public function test_the_next_admin_can_carry_on_after_the_sender_left(): void
    {
        $ken = Member::factory()->create();
        $circular = Circulars::send($this->admin, '題', '本文', null);
        $next = Member::factory()->create(['admin_granted_at' => now()]);
        $circular->update(['owner_id' => null]);
        $this->assertSame([$ken->id], array_column($this->people($next, $circular)['waiting'], 'id'));
        $this->post($circular->url().'/delete')->assertRedirect('/circulars');
        $this->assertSame(0, Circular::query()->count());
    }
}

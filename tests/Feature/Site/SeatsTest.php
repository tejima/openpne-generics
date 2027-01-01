<?php

namespace Tests\Feature\Site;

use App\Features\Group\GroupRole;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Site\Seats\Seat;
use App\Site\Seats\SeatKitSource;
use App\Site\Seats\SeatRoom;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\ShapesAudience;
use Tests\TestCase;

/** 座席表（App\Site\Seats、章 day5）: 名前を並べる → 座る → 「知ってるよ」 */
class SeatsTest extends TestCase
{
    use RefreshDatabase;
    use ShapesAudience;

    private Member $owner;

    private SeatRoom $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = Member::factory()->create(['name' => '幹事', 'admin_granted_at' => now()]);
        $this->assertSame('done', $this->make()['outcome']);
        $this->room = SeatRoom::query()->sole();
    }

    /** @return array<string, mixed> */
    private function make(?Member $by = null): array
    {
        Artisan::call('priv8:kit:make', ['kind' => 'seats', 'spec' => json_encode(['title' => '3年B組']), '--by' => (string) ($by ?? $this->owner)->getKey(), '--actor' => 'ai-manager', '--json' => true]);

        return json_decode(Artisan::output(), true)['results'][0];
    }

    private function classmate(string $name): Member
    {
        $member = Member::factory()->create(['name' => $name]);
        GroupMember::query()->firstOrCreate(['group_id' => $this->room->group_id, 'member_id' => $member->getKey()], ['role' => GroupRole::Member]);

        return $member;
    }

    private function names(string $lines): void
    {
        $this->actingAs($this->owner)->post("/seats/{$this->room->id}/names", ['names' => $lines])->assertSessionHasNoErrors();
    }

    private function seat(string $name): Seat
    {
        return Seat::query()->where('name', $name)->sole();
    }

    /** @return array<string, mixed> その人の画面に出る席 */
    private function seen(Member $viewer, string $name): array
    {
        $found = [];
        $this->actingAs($viewer)->get("/seats/{$this->room->id}")->assertOk()->assertInertia(function (AssertableInertia $page) use (&$found, $name): void {
            $found = collect($page->toArray()['props']['seats'])->firstWhere('name', $name);
        });

        return $found;
    }

    public function test_the_manager_opens_one_room_and_a_second_ask_changes_nothing(): void
    {
        $this->assertSame('unchanged', $this->make()['outcome']);
        $this->assertSame(1, SeatRoom::query()->count());
        $other = $this->classmate('ほかの人');
        $this->assertSame('refused', $this->make($other)['outcome']);
    }

    public function test_pasted_names_become_seats_once(): void
    {
        $this->names("1. 佐藤 花子\n・鈴木 一郎\n\n　3　田中 実\n佐藤 花子");
        $this->assertSame(['佐藤 花子', '鈴木 一郎', '田中 実'], $this->room->seats()->orderBy('id')->pluck('name')->all());
        $this->actingAs($this->owner)->post("/seats/{$this->room->id}/names", ['names' => '佐藤 花子'])->assertSessionHasErrors('names');
        $this->actingAs($this->classmate('だれか'))->post("/seats/{$this->room->id}/names", ['names' => '山本'])->assertForbidden();
    }

    public function test_a_classmate_sits_under_the_old_name_and_has_one_seat(): void
    {
        $this->names("佐藤 花子\n鈴木 一郎");
        $hanako = $this->classmate('高橋 花子');
        $this->actingAs($hanako)->post("/seats/seat/{$this->seat('鈴木 一郎')->id}/sit")->assertSessionHasNoErrors();
        $this->actingAs($hanako)->post("/seats/seat/{$this->seat('佐藤 花子')->id}/sit")->assertSessionHasNoErrors();
        $this->assertNull($this->seat('鈴木 一郎')->member_id);
        $this->assertSame('高橋 花子', $this->seen($this->owner, '佐藤 花子')['person']['name']);

        $late = $this->classmate('あとの人');
        $this->actingAs($late)->post("/seats/seat/{$this->seat('佐藤 花子')->id}/sit")->assertSessionHasErrors('seat');
        $this->actingAs($late)->post("/seats/seat/{$this->seat('佐藤 花子')->id}/leave")->assertForbidden();
        $this->actingAs($this->owner)->post("/seats/seat/{$this->seat('佐藤 花子')->id}/leave")->assertRedirect();
        $this->assertNull($this->seat('佐藤 花子')->member_id);
    }

    public function test_only_the_organiser_learns_who_knows(): void
    {
        $this->names('田中 実');
        $friend = $this->classmate('木村');
        $url = "/seats/seat/{$this->seat('田中 実')->id}/know";
        $this->actingAs($friend)->post($url)->assertRedirect();
        $notices = fn () => DB::table('notifications')->where('notifiable_id', $this->owner->getKey())->where('data', 'like', '%site_seats_hint%')->count();
        $this->assertSame(1, $notices());
        $this->assertSame('木村', $this->seen($this->owner, '田中 実')['knownBy'][0]['name']);
        $seen = $this->seen($this->classmate('ほかの人'), '田中 実');
        $this->assertTrue($seen['clue']);
        $this->assertSame([], $seen['knownBy']);
        $this->actingAs($friend)->post($url);
        $this->assertFalse($this->seen($this->owner, '田中 実')['clue']);
    }

    public function test_nobody_outside_the_group_sees_the_names(): void
    {
        $this->names('田中 実');
        $outsider = Member::factory()->create();
        GroupMember::query()->where('member_id', $outsider->getKey())->delete();
        $seat = $this->seat('田中 実')->id;
        $this->actingAs($outsider)->get("/seats/{$this->room->id}")->assertNotFound();
        $this->actingAs($outsider)->post("/seats/seat/$seat/sit")->assertNotFound();
        $this->actingAs($outsider)->post("/seats/seat/$seat/know")->assertNotFound();
        $this->assertSame([], app(SeatKitSource::class)->cards($outsider, [$this->room->id]));
        $this->assertSame([], app(SeatKitSource::class)->ofGroup($outsider, Group::query()->findOrFail($this->room->group_id)));
        $this->actingAs($outsider)->get('/seats')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('rooms', [])->where('siteAppsInUse', []));
        $this->actingAs($this->owner)->get("/seats/{$this->room->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('siteAppsInUse', ['site-seats']));
    }

    public function test_a_blocked_or_departed_classmate_looks_like_an_empty_seat(): void
    {
        $this->names("佐藤 花子\n鈴木 一郎");
        $hanako = $this->classmate('花子');
        $viewer = $this->classmate('見る人');
        $this->actingAs($hanako)->post("/seats/seat/{$this->seat('佐藤 花子')->id}/sit");
        $line = fn (Member $m): string => app(SeatKitSource::class)->cards($m, [$this->room->id])[$this->room->id]->line;
        $this->assertStringStartsWith('1 人', (string) $line($viewer));

        $this->block($hanako, $viewer);
        $this->assertNull($this->seen($viewer, '佐藤 花子')['person']);
        $this->assertStringStartsWith('0 人', (string) $line($viewer));
        $this->assertSame('花子', $this->seen($this->owner, '佐藤 花子')['person']['name']);

        GroupMember::query()->where(['group_id' => $this->room->group_id, 'member_id' => $hanako->getKey()])->delete();
        $this->assertNull($this->seen($this->owner, '佐藤 花子')['person']);
        $this->actingAs($viewer)->post("/seats/seat/{$this->seat('佐藤 花子')->id}/sit")->assertSessionHasNoErrors();
    }

    public function test_an_ai_does_not_sit(): void
    {
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $this->names('田中 実');
        $ai = Member::factory()->aiAccount($this->owner)->create();
        GroupMember::query()->firstOrCreate(['group_id' => $this->room->group_id, 'member_id' => $ai->getKey()], ['role' => GroupRole::Member]);
        $this->actingAs($ai)->post("/seats/seat/{$this->seat('田中 実')->id}/sit");
        $this->assertNull($this->seat('田中 実')->member_id);
    }
}

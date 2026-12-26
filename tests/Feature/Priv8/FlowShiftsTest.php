<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Flow\FlowShiftNotice;
use App\Features\Priv8Flow\FlowShiftReminders;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * priv8: 当番（flow-shifts）。状態の流れ・人数の上限・権限・足りない順・監査・催促・iCal・呼び名、オフのとき。
 */
class FlowShiftsTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $admin;

    private Member $steward;

    /** @var list<Member> */
    private array $members;

    private string $scheduled;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.flow_time_slots' => true, 'priv8.flow_shifts' => true, 'priv8.audit' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-25 09:00:00'));
        $this->group = Group::factory()->create();
        $this->admin = Member::factory()->create();
        $this->steward = Member::factory()->create();
        $this->members = Member::factory()->count(4)->create()->all();
        GroupMember::factory()->admin()->create(['group_id' => $this->group->id, 'member_id' => $this->admin->id]);
        foreach ([$this->steward, ...$this->members] as $m) {
            GroupMember::factory()->create(['group_id' => $this->group->id, 'member_id' => $m->id]);
        }
        $this->scheduled = CarbonImmutable::parse('2026-12-26 10:00:00')->toIso8601String();
    }

    private function url(string $path = ''): string
    {
        return "/flow/{$this->group->id}/shifts{$path}";
    }

    /** 役目を作り、明日 10:00〜12:00 の枠に付ける。返すのは枠の id */
    private function shiftSlot(bool $approval = false, int $min = 2, ?int $max = 3, int $weight = 1, string $title = '受付'): int
    {
        $this->actingAs($this->admin)->postJson($this->url('/rotas'), [
            'title' => $title.'の役目', 'phase' => 'event', 'needs_approval' => $approval, 'steward_member_id' => $this->steward->id, 'weight' => $weight,
        ])->assertOk();
        $rota = (int) DB::table('priv8_flow_rotas')->max('id');
        $this->actingAs($this->admin)->postJson("/flow/{$this->group->id}/slots", [
            'title' => $title, 'starts_at' => $this->scheduled, 'minutes' => 120, 'recurrence' => 'none',
            'rota_id' => $rota, 'min_people' => $min, 'max_people' => $max,
        ])->assertOk();

        return (int) DB::table('priv8_flow_slots')->max('id');
    }

    private function signupStatus(int $slot, Member $m): ?string
    {
        return DB::table('priv8_flow_shift_signups')->where('slot_id', $slot)->where('member_id', $m->id)->value('status');
    }

    public function test_off_means_404_and_the_slot_api_stays_as_it_was(): void
    {
        $slot = $this->shiftSlot();
        config(['priv8.flow_shifts' => false]);

        $this->actingAs($this->members[0])->getJson($this->url())->assertNotFound();
        $this->actingAs($this->members[0])->postJson($this->url("/{$slot}/signup"), ['scheduled' => $this->scheduled])->assertNotFound();
        $this->actingAs($this->members[0])->get($this->url('/calendar.ics'))->assertNotFound();
        $state = $this->actingAs($this->members[0])->getJson("/flow/{$this->group->id}/slots")->assertOk()->json();
        $this->assertArrayNotHasKey('shifts', $state);
        $this->assertArrayNotHasKey('rotaId', $state['slots'][0]);

        // 時間の枠がオフなら、当番がオンでも 404
        config(['priv8.flow_shifts' => true, 'priv8.flow_time_slots' => false]);
        $this->actingAs($this->members[0])->getJson($this->url())->assertNotFound();
    }

    public function test_signing_up_without_approval_confirms_and_the_max_stops_more(): void
    {
        $slot = $this->shiftSlot(approval: false, min: 2, max: 2);
        [$a, $b, $c] = $this->members;

        $this->actingAs($a)->postJson($this->url("/{$slot}/signup"), ['scheduled' => $this->scheduled])->assertOk()
            ->assertJsonPath('board.0.confirmed', 1)->assertJsonPath('board.0.short', 1)->assertJsonPath('board.0.mine', 'confirmed');
        $this->actingAs($a)->postJson($this->url("/{$slot}/signup"), ['scheduled' => $this->scheduled])->assertStatus(422)->assertJsonPath('error', 'taken');
        $this->actingAs($b)->postJson($this->url("/{$slot}/signup"), ['scheduled' => $this->scheduled])->assertOk()->assertJsonPath('board.0.short', 0);
        $this->actingAs($c)->postJson($this->url("/{$slot}/signup"), ['scheduled' => $this->scheduled])->assertStatus(422)->assertJsonPath('error', 'full');

        // 確定の取り消しは辞退になり、席が空く。辞退した回には手を挙げ直せない
        $this->actingAs($b)->postJson($this->url("/{$slot}/withdraw"), ['scheduled' => $this->scheduled])->assertOk();
        $this->assertSame('declined', $this->signupStatus($slot, $b));
        $this->actingAs($b)->postJson($this->url("/{$slot}/signup"), ['scheduled' => $this->scheduled])->assertStatus(422);
        $this->actingAs($c)->postJson($this->url("/{$slot}/signup"), ['scheduled' => $this->scheduled])->assertOk();

        // 当番の付いていない回・ない回には手を挙げられない
        $this->actingAs($c)->postJson($this->url("/{$slot}/signup"), ['scheduled' => '2026-12-27T10:00:00+09:00'])->assertStatus(422);
    }

    public function test_the_state_flow_only_takes_the_decided_moves(): void
    {
        $slot = $this->shiftSlot(approval: true, min: 1, max: null);
        [$a, $b, $c] = $this->members;
        foreach ([$a, $b, $c] as $m) {
            $this->actingAs($m)->postJson($this->url("/{$slot}/signup"), ['scheduled' => $this->scheduled])->assertOk();
            $this->assertSame('pending', $this->signupStatus($slot, $m));
        }
        $id = fn (Member $m) => (int) DB::table('priv8_flow_shift_signups')->where('member_id', $m->id)->value('id');

        // メンバーは決められない
        $this->actingAs($b)->postJson($this->url('/signups/'.$id($a)), ['move' => 'confirm'])->assertForbidden();
        // 世話役が確定・断る
        $this->actingAs($this->steward)->postJson($this->url('/signups/'.$id($a)), ['move' => 'confirm'])->assertOk();
        $this->actingAs($this->steward)->postJson($this->url('/signups/'.$id($b)), ['move' => 'refuse', 'reason' => '人数が足りた'])->assertOk();
        $this->assertSame(['confirmed', 'refused'], [$this->signupStatus($slot, $a), $this->signupStatus($slot, $b)]);

        // 決めていない動き: 断られた→確定、確定→確定、申し込み中→来なかった
        $this->actingAs($this->steward)->postJson($this->url('/signups/'.$id($b)), ['move' => 'confirm'])->assertStatus(422);
        $this->actingAs($this->steward)->postJson($this->url('/signups/'.$id($a)), ['move' => 'confirm'])->assertStatus(422);
        $this->actingAs($this->steward)->postJson($this->url('/signups/'.$id($c)), ['move' => 'no_show'])->assertStatus(422);
        $this->actingAs($this->steward)->postJson($this->url('/signups/'.$id($a)), ['move' => 'decline'])->assertStatus(422);

        // 来なかったは始まってから
        $this->actingAs($this->steward)->postJson($this->url('/signups/'.$id($a)), ['move' => 'no_show'])->assertStatus(422);
        $this->travelTo(CarbonImmutable::parse('2026-12-26 10:30:00'));
        $this->actingAs($this->steward)->postJson($this->url('/signups/'.$id($a)), ['move' => 'no_show'])->assertOk();
        $this->assertSame('no_show', $this->signupStatus($slot, $a));

        // 申し込み中の取り消しは行が消える
        $this->actingAs($c)->postJson($this->url("/{$slot}/withdraw"), ['scheduled' => $this->scheduled])->assertOk();
        $this->assertNull($this->signupStatus($slot, $c));
        $this->actingAs($c)->postJson($this->url("/{$slot}/withdraw"), ['scheduled' => $this->scheduled])->assertStatus(422);
    }

    public function test_permissions_for_rotas_assigning_and_drafts(): void
    {
        $slot = $this->shiftSlot();
        [$a, $b] = $this->members;
        $rota = (int) DB::table('priv8_flow_rotas')->value('id');

        $this->actingAs($a)->postJson($this->url('/rotas'), ['title' => 'x'])->assertForbidden();
        $this->actingAs($this->steward)->postJson($this->url("/rotas/{$rota}"), ['title' => 'x'])->assertForbidden();
        $this->actingAs($a)->postJson($this->url("/{$slot}/assign"), ['scheduled' => $this->scheduled, 'member_id' => $b->id])->assertForbidden();
        $this->actingAs($a)->getJson($this->url("/{$slot}/draft?scheduled=".urlencode($this->scheduled)))->assertForbidden();
        $this->actingAs($a)->getJson($this->url())->assertOk()->assertJsonPath('members', []);

        // 世話役は人を入れられ（すぐ確定）、声かけの案を受け取れる
        $this->actingAs($this->steward)->postJson($this->url("/{$slot}/assign"), ['scheduled' => $this->scheduled, 'member_id' => $b->id])->assertOk();
        $this->assertSame('confirmed', $this->signupStatus($slot, $b));
        $this->assertNotNull(DB::table('priv8_flow_shift_signups')->where('member_id', $b->id)->value('assigned_by'));
        $text = $this->actingAs($this->steward)->getJson($this->url("/{$slot}/draft?scheduled=".urlencode($this->scheduled)))->assertOk()->json('text');
        $this->assertStringContainsString('あと1人足りません', $text);

        // グループに入っていない人は（公開のチャンネルを読めても）手を挙げられず、入れられもしない
        $outsider = Member::factory()->create();
        $this->actingAs($outsider)->postJson($this->url("/{$slot}/signup"), ['scheduled' => $this->scheduled])->assertStatus(422)->assertJsonPath('error', 'not-member');
        $this->actingAs($this->steward)->postJson($this->url("/{$slot}/assign"), ['scheduled' => $this->scheduled, 'member_id' => $outsider->id])->assertStatus(422);

        // 役目を消すと、枠はふつうの枠に戻る
        $this->actingAs($this->admin)->postJson($this->url("/rotas/{$rota}/delete"))->assertOk()->assertJsonPath('board', []);
        $this->assertNull(DB::table('priv8_flow_slots')->where('id', $slot)->value('rota_id'));
    }

    public function test_the_board_sorts_by_shortfall_times_weight_and_marks_rotas_without_a_steward(): void
    {
        $light = $this->shiftSlot(min: 3, max: null, weight: 1, title: '片付け');   // 足りない 3 × 1 = 3
        $heavy = $this->shiftSlot(min: 1, max: null, weight: 6, title: '救護');     // 足りない 1 × 6 = 6
        $full = $this->shiftSlot(min: 1, max: null, weight: 6, title: '受付');      // 足りない 0
        $this->actingAs($this->members[0])->postJson($this->url("/{$full}/signup"), ['scheduled' => $this->scheduled])->assertOk();

        $res = $this->actingAs($this->members[1])->getJson($this->url())->assertOk();
        $this->assertSame([$heavy, $light, $full], array_column($res->json('board'), 'slotId'));
        $this->assertSame(['shift' => '当番', 'rota' => '役目', 'steward' => '世話役'], $res->json('words'));

        // 世話役の空いた役目は stewardId が空（画面が赤い印を付ける）
        DB::table('priv8_flow_rotas')->where('title', '救護の役目')->update(['steward_member_id' => null]);
        $rotas = collect($this->actingAs($this->members[1])->getJson($this->url())->json('rotas'))->keyBy('title');
        $this->assertNull($rotas['救護の役目']['stewardId']);
        $this->assertSame($this->steward->id, $rotas['受付の役目']['stewardId']);
    }

    public function test_the_audit_log_keeps_who_did_what_to_whom_and_stays_off_when_off(): void
    {
        $slot = $this->shiftSlot(approval: true);
        [$a] = $this->members;
        $this->actingAs($a)->postJson($this->url("/{$slot}/signup"), ['scheduled' => $this->scheduled])->assertOk();
        $id = (int) DB::table('priv8_flow_shift_signups')->value('id');
        $this->actingAs($this->steward)->postJson($this->url("/signups/{$id}"), ['move' => 'confirm'])->assertOk();
        $this->actingAs($a)->postJson($this->url("/{$slot}/withdraw"), ['scheduled' => $this->scheduled])->assertOk();

        $logs = DB::table('priv8_audit_logs')->where('subject_type', 'shift_signup')->orderBy('id')->get();
        $this->assertSame(['shift.signup', 'shift.confirm', 'shift.decline'], $logs->pluck('action')->all());
        $this->assertSame([$a->id, $this->steward->id, $a->id], $logs->pluck('actor_member_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([$a->id, $a->id, $a->id], $logs->pluck('target_member_id')->map(fn ($v) => (int) $v)->all());

        config(['priv8.audit' => false]);
        $before = DB::table('priv8_audit_logs')->count();
        $this->actingAs($this->members[1])->postJson($this->url("/{$slot}/signup"), ['scheduled' => $this->scheduled])->assertOk();
        $this->assertSame($before, DB::table('priv8_audit_logs')->count());
    }

    public function test_reminders_go_once_to_the_confirmed_and_to_the_steward_when_short(): void
    {
        Notification::fake();
        $slot = $this->shiftSlot(min: 2, max: null);
        $this->actingAs($this->members[0])->postJson($this->url("/{$slot}/signup"), ['scheduled' => $this->scheduled])->assertOk();

        // 25 時間より前はまだ送らない
        $this->assertSame(0, FlowShiftReminders::run(CarbonImmutable::parse('2026-12-25 08:30:00')));
        $this->assertSame(2, FlowShiftReminders::run(CarbonImmutable::parse('2026-12-25 09:30:00')));
        $this->assertSame(0, FlowShiftReminders::run(CarbonImmutable::parse('2026-12-25 09:40:00')));

        Notification::assertSentTo($this->members[0], FlowShiftNotice::class, fn (FlowShiftNotice $n) => str_contains($n->text, '「受付」の当番です'));
        Notification::assertSentTo($this->steward, FlowShiftNotice::class, fn (FlowShiftNotice $n) => str_contains($n->text, 'あと1人足りません'));
        Notification::assertNotSentTo($this->members[1], FlowShiftNotice::class);
    }

    public function test_the_calendar_lists_my_confirmed_shifts_and_the_words_can_change(): void
    {
        config(['priv8.shift_words' => 'シフト,持ち場,リーダー']);
        $slot = $this->shiftSlot();
        $this->actingAs($this->members[0])->postJson($this->url("/{$slot}/signup"), ['scheduled' => $this->scheduled])->assertOk()
            ->assertJsonPath('words', ['shift' => 'シフト', 'rota' => '持ち場', 'steward' => 'リーダー']);

        $ics = $this->actingAs($this->members[0])->get($this->url('/calendar.ics'))->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8')->getContent();
        $this->assertStringContainsString('DTSTART:'.CarbonImmutable::parse($this->scheduled)->utc()->format('Ymd\THis\Z'), $ics);
        $this->assertStringContainsString('SUMMARY:シフト: 受付（受付の役目）', $ics);
        $other = $this->actingAs($this->members[1])->get($this->url('/calendar.ics'))->assertOk()->getContent();
        $this->assertStringNotContainsString('BEGIN:VEVENT', $other);
    }
}

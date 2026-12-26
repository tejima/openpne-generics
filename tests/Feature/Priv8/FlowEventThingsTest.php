<?php

namespace Tests\Feature\Priv8;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Priv8Forms\Form;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockTitle;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** priv8: イベント（時間の枠の1回）に物をまとめる（flow-event-things、App\Features\Priv8Flow\SlotThings） */
class FlowEventThingsTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $admin;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'http://localhost', 'priv8.flow_time_slots' => true, 'priv8.flow_slot_scroll' => true, 'priv8.kit_fusion' => true,
            'priv8.flow_event_things' => true, 'priv8.forms' => true, 'priv8.stock' => true,
        ]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00'));
        Member::factory()->create();
        $this->group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        [$this->admin, $this->member] = Member::factory()->count(2)->create();
        GroupMember::factory()->admin()->create(['group_id' => $this->group->id, 'member_id' => $this->admin->id]);
        GroupMember::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->member->id]);
    }

    private function url(string $path = ''): string
    {
        return "/flow/{$this->group->id}/slots{$path}";
    }

    private function iso(string $at): string
    {
        return CarbonImmutable::parse($at)->toIso8601String();
    }

    private function slot(string $start, string $recurrence = 'none'): int
    {
        $this->actingAs($this->admin)->postJson($this->url(), ['title' => '川の日', 'starts_at' => $this->iso($start), 'minutes' => 60, 'recurrence' => $recurrence])->assertOk();

        return (int) DB::table('priv8_flow_slots')->max('id');
    }

    /** @param  array<string, mixed>  $over */
    private function form(array $over = []): Form
    {
        return Form::query()->create($over + [
            'owner_id' => $this->admin->id, 'scope' => Form::SCOPE_GROUP, 'group_id' => $this->group->id, 'title' => '出欠',
            'questions' => [['id' => 'a', 'type' => 'short', 'title' => '名前']], 'status' => Form::STATUS_OPEN,
        ]);
    }

    private function add(Member $as, int $slot, string $scheduled, string $href)
    {
        return $this->actingAs($as)->postJson($this->url("/{$slot}/things"), ['scheduled' => $this->iso($scheduled), 'href' => $href]);
    }

    /** @return array<string, list<string>> 開始 → 付いている物の題 */
    private function things(Member $as, string $what = 'things'): array
    {
        $out = [];
        foreach ($this->actingAs($as)->getJson($this->url())->assertOk()->json('occurrences') as $o) {
            $titles = array_column($what === 'things' ? array_column($o['things'], 'card') : $o[$what], 'title');
            if ($titles !== []) {
                $out[CarbonImmutable::parse($o['startsAt'])->format('m-d H:i')] = $titles;
            }
        }

        return $out;
    }

    public function test_it_is_off_by_default(): void
    {
        config(['priv8.flow_event_things' => false]);
        $slot = $this->slot('2027-02-10 20:00');
        $state = $this->actingAs($this->admin)->getJson($this->url())->assertOk()->json();
        // 遠い予定も、今までどおり出ない
        $this->assertSame([false, []], [$state['events'], $state['occurrences']]);
        $this->add($this->admin, $slot, '2027-02-10 20:00', '/forms/1')->assertNotFound();
    }

    public function test_things_gather_on_an_event_weeks_ahead_and_move_with_it(): void
    {
        $slot = $this->slot('2027-02-10 20:00');
        $form = $this->form();
        $this->add($this->admin, $slot, '2027-02-10 20:00', "http://localhost/forms/{$form->id}")->assertOk();
        $this->add($this->admin, $slot, '2027-02-10 20:00', "/forms/{$form->id}")->assertOk();
        $this->assertSame(['02-10 20:00' => ['出欠']], $this->things($this->member));

        $this->actingAs($this->admin)->postJson($this->url("/{$slot}"), ['title' => '川の日', 'starts_at' => $this->iso('2027-02-11 19:00'), 'minutes' => 60, 'recurrence' => 'none'])->assertOk();
        $this->assertSame(['02-11 19:00' => ['出欠']], $this->things($this->member));

        // 見られなくなった物は、何も言わずに消える
        $form->update(['status' => Form::STATUS_DRAFT]);
        $this->assertSame([], $this->things($this->member));
        $form->update(['status' => Form::STATUS_OPEN]);

        $id = (int) DB::table('priv8_flow_slot_things')->value('id');
        $this->actingAs($this->member)->postJson($this->url("/things/{$id}/delete"))->assertOk();
        $this->assertCount(1, $this->things($this->member));
        $this->actingAs($this->admin)->postJson($this->url("/things/{$id}/delete"))->assertOk();
        $this->assertSame([], $this->things($this->member));
    }

    public function test_a_weekly_slot_keeps_things_to_their_own_week_and_moves_them_together(): void
    {
        $slot = $this->slot('2026-12-20 15:00', 'weekly');
        $this->add($this->admin, $slot, '2026-12-20 15:00', '/forms/'.$this->form(['title' => '今週'])->id)->assertOk();
        $this->add($this->admin, $slot, '2026-12-27 15:00', '/forms/'.$this->form(['title' => '来週'])->id)->assertOk();
        $this->assertSame(['12-20 15:00' => ['今週'], '12-27 15:00' => ['来週']], $this->things($this->member));
        $this->add($this->admin, $slot, '2026-12-22 15:00', '/forms/1')->assertNotFound();

        $this->actingAs($this->admin)->postJson($this->url("/{$slot}"), ['title' => '川の日', 'starts_at' => $this->iso('2026-12-20 18:00'), 'minutes' => 60, 'recurrence' => 'weekly'])->assertOk();
        $this->assertSame(['12-20 18:00' => ['今週'], '12-27 18:00' => ['来週']], $this->things($this->member));
    }

    public function test_what_can_be_added_and_by_whom(): void
    {
        $slot = $this->slot('2026-12-21 20:00');
        $form = $this->form();
        $this->add($this->member, $slot, '2026-12-21 20:00', "/forms/{$form->id}")->assertStatus(422);
        $this->add($this->admin, $slot, '2026-12-21 20:00', '/forms/'.$this->form(['status' => Form::STATUS_DRAFT])->id)->assertStatus(422);
        $this->add($this->admin, $slot, '2026-12-21 20:00', 'https://example.com/')->assertStatus(422);
        $other = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->add($this->admin, $slot, '2026-12-21 20:00', '/forms/'.$this->form(['group_id' => $other->id])->id)->assertStatus(422);
        $this->actingAs(Member::factory()->create())->postJson($this->url("/{$slot}/things"), ['scheduled' => $this->iso('2026-12-21 20:00'), 'href' => "/forms/{$form->id}"])->assertNotFound();
        $this->assertSame([], $this->things($this->admin));
    }

    public function test_after_the_end_the_talk_is_gathered_and_anyone_may_write_it_up(): void
    {
        $slot = $this->slot('2026-12-20 13:00');
        $attached = $this->form();
        $this->add($this->admin, $slot, '2026-12-20 13:00', "/forms/{$attached->id}")->assertOk();
        $stock = StockPage::query()->create(['title' => '川の日のまとめ', 'scope' => StockPage::SCOPE_MEMBERS, 'content' => '本文', 'created_by' => $this->member->id]);
        $url = StockTitle::url($stock->title);
        $this->travelTo(CarbonImmutable::parse('2026-12-20 13:30:00'));
        $during = $this->form(['title' => '次はどこ']);
        foreach (["http://localhost/forms/{$during->id}", "http://localhost/forms/{$during->id} もう一度", "http://localhost/forms/{$attached->id}"] as $body) {
            GroupMessage::query()->create(['group_id' => $this->group->id, 'member_id' => $this->admin->id, 'body' => $body]);
        }
        // 終わるまでは、会話の分も Stock も無い
        $this->assertSame([], $this->things($this->member, 'talked'));
        $this->add($this->member, $slot, '2026-12-20 13:00', $url)->assertStatus(422);

        $this->travelTo(CarbonImmutable::parse('2026-12-20 15:00:00'));
        GroupMessage::query()->create(['group_id' => $this->group->id, 'member_id' => $this->admin->id, 'body' => 'http://localhost/forms/'.$this->form(['title' => '終わったあと'])->id]);
        $this->assertSame(['12-20 13:00' => ['次はどこ']], $this->things($this->member, 'talked'));
        $this->assertTrue($this->getJson($this->url())->json('occurrences.0.canWriteUp'));
        $this->add($this->member, $slot, '2026-12-20 13:00', $url)->assertOk()->assertJsonPath('occurrences.0.canWriteUp', false);

        // 枠を消しても、2週間たっても、巻に残る
        $this->actingAs($this->admin)->postJson($this->url("/{$slot}/delete"))->assertOk();
        $this->assertSame(['12-20 13:00' => ['出欠', '川の日のまとめ']], $this->things($this->member));
        $this->travelTo(CarbonImmutable::parse('2027-02-01 12:00:00'));
        $old = $this->getJson($this->url('/volumes?'.http_build_query(['from' => $this->iso('2026-12-19'), 'to' => $this->iso('2026-12-22')])))->assertOk()->json('occurrences.0');
        $this->assertSame([2, 1, false], [count($old['things']), count($old['talked']), $old['canWriteUp']]);
    }

    public function test_deleting_a_slot_that_has_not_happened_lets_its_things_go(): void
    {
        $slot = $this->slot('2026-12-21 20:00');
        $form = $this->form();
        $this->add($this->admin, $slot, '2026-12-21 20:00', "/forms/{$form->id}")->assertOk();
        $this->actingAs($this->admin)->postJson($this->url("/{$slot}/delete"))->assertOk();
        $this->assertSame(0, DB::table('priv8_flow_slot_things')->count());
        $this->assertModelExists($form);
    }
}

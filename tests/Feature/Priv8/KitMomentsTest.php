<?php

namespace Tests\Feature\Priv8;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormResponse;
use App\Features\Priv8Tickets\TicketEvent;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: 物の節目を Flow の会話に 1 行で挟む（kit-moments、App\Features\Priv8Kit\KitMoments） */
class KitMomentsTest extends TestCase
{
    use RefreshDatabase;

    private Member $hanako;

    private Member $taro;

    private Group $camp;

    private Group $kitchen;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost', 'priv8.kit_fusion' => true, 'priv8.kit_moments' => true, 'priv8.forms' => true, 'priv8.tickets' => true]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        Member::factory()->create();
        [$this->hanako, $this->taro] = Member::factory()->count(2)->create();
        [$this->camp, $this->kitchen] = Group::factory()->count(2)->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        foreach ([[$this->camp, $this->hanako], [$this->camp, $this->taro], [$this->kitchen, $this->hanako]] as [$group, $member]) {
            GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $member->id]);
        }
    }

    /** @param  array<string, mixed>  $over */
    private function form(array $over = [], array $answers = ['川', '川', '山']): Form
    {
        $form = Form::query()->create($over + [
            'owner_id' => $this->hanako->id, 'scope' => Form::SCOPE_GROUP, 'group_id' => $this->camp->id, 'title' => 'どこに行く',
            'questions' => [['id' => 'a', 'type' => 'choice', 'title' => '行き先', 'required' => true, 'options' => ['川', '山', '海']]],
            'status' => Form::STATUS_OPEN, 'show_summary' => true,
        ]);
        foreach ($answers as $answer) {
            FormResponse::query()->create(['form_id' => $form->id, 'answers' => ['answers' => ['a' => $answer], 'other' => []]]);
        }

        return $form;
    }

    /** @return list<array<string, mixed>> */
    private function moments(Member $viewer, Group $group): array
    {
        return $this->actingAs($viewer)->getJson("/flow/{$group->id}/moments")->assertOk()->json('moments');
    }

    public function test_it_is_off_by_default_and_needs_the_fusion_too(): void
    {
        foreach ([['priv8.kit_moments' => false], ['priv8.kit_moments' => true, 'priv8.kit_fusion' => false]] as $settings) {
            config($settings);
            $this->actingAs($this->hanako)->getJson("/flow/{$this->camp->id}/moments")->assertNotFound();
            $this->actingAs($this->hanako)->get("/flow/{$this->camp->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('kitMoments', false));
        }
        config(['priv8.kit_fusion' => true]);
        $this->actingAs($this->hanako)->get("/flow/{$this->camp->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('kitMoments', true));
        $this->actingAs($this->taro)->getJson("/flow/{$this->kitchen->id}/moments")->assertNotFound();
    }

    public function test_a_closed_form_flows_into_its_group_with_the_result(): void
    {
        $form = $this->form(['closes_at' => now()->addHour()]);
        $this->assertSame([], $this->moments($this->taro, $this->camp));

        $this->travel(2)->hours();
        $row = $this->moments($this->taro, $this->camp)[0];
        $this->assertSame('「どこに行く」が締め切られました', $row['text']);
        $this->assertSame('「川」が最多（3件中 2票）', $row['detail']);
        $this->assertSame(['結果を見る', "/forms/{$form->id}#results"], [$row['action'], $row['href']]);
        $this->assertTrue($form->closes_at->equalTo($row['at']));
        $this->assertSame([], $this->moments($this->hanako, $this->kitchen));

        // 書き込みも未読も増えない
        $this->assertSame(0, GroupMessage::query()->count());

        // 締め切りを延ばしたら消える
        $form->update(['closes_at' => now()->addDay()]);
        $this->assertSame([], $this->moments($this->taro, $this->camp));
    }

    public function test_closing_by_hand_counts_and_reopening_takes_it_back(): void
    {
        $form = $this->form(['show_summary' => false]);
        $this->actingAs($this->hanako)->post("/forms/{$form->id}/status", ['status' => 'closed']);
        // 結果を見せない設定なら、中身は言わない（作った人には見える）
        $row = $this->moments($this->taro, $this->camp)[0];
        $this->assertSame(['回答 3件', '見る'], [$row['detail'], $row['action']]);
        $this->assertStringContainsString('川', $this->moments($this->hanako, $this->camp)[0]['detail']);

        $this->actingAs($this->hanako)->post("/forms/{$form->id}/status", ['status' => 'open']);
        $this->assertSame([], $this->moments($this->taro, $this->camp));
    }

    public function test_a_form_nobody_answered_and_ones_closed_before_this_existed_stay_quiet(): void
    {
        $this->form(['closes_at' => now()->subMinute()], []);
        $old = $this->form(['status' => Form::STATUS_CLOSED]);
        DB::table('priv8_forms')->where('id', $old->id)->update(['closed_at' => null]);

        $this->assertSame([], $this->moments($this->hanako, $this->camp));
    }

    public function test_the_result_is_one_line_only_when_it_can_be(): void
    {
        $at = ['closes_at' => now()->subMinute()];
        $this->form($at, ['川', '山']);
        $this->form($at, ['川', '山', '海']);

        $this->assertSame(['「川」と「山」が同数（2件中 1票）', '回答 3件'], array_column($this->moments($this->taro, $this->camp), 'detail'));
    }

    public function test_things_that_ended_together_keep_the_order_they_were_made_in(): void
    {
        $at = ['closes_at' => now()->subMinute()];
        $ids = array_map(fn (): string => 'form-'.$this->form($at)->id, range(1, 11)); // 番号のけたが変わっても

        $this->assertSame($ids, array_column($this->moments($this->taro, $this->camp), 'key'));
    }

    public function test_things_for_everyone_flow_only_where_they_were_talked_about_before(): void
    {
        $form = $this->form(['scope' => Form::SCOPE_MEMBERS, 'group_id' => null, 'closes_at' => now()->addHour()]);
        GroupMessage::query()->create(['group_id' => $this->camp->id, 'member_id' => $this->hanako->id, 'body' => "http://localhost/forms/{$form->id}"]);
        $this->travel(2)->hours();
        // 締め切ったあとに貼っても、前に戻って行は増えない
        GroupMessage::query()->create(['group_id' => $this->kitchen->id, 'member_id' => $this->hanako->id, 'body' => "http://localhost/forms/{$form->id}"]);

        $this->assertCount(1, $this->moments($this->hanako, $this->camp));
        $this->assertSame([], $this->moments($this->hanako, $this->kitchen));

        // ほかのグループだけの物は、リンクを貼っても出ない
        $own = $this->form(['closes_at' => now()->addMinute()]);
        GroupMessage::query()->create(['group_id' => $this->kitchen->id, 'member_id' => $this->hanako->id, 'body' => "http://localhost/forms/{$own->id}"]);
        $this->travel(5)->minutes();
        $this->assertSame([], $this->moments($this->hanako, $this->kitchen));
    }

    public function test_ticket_sales_flow_when_the_first_type_goes_on_sale(): void
    {
        // 作る間に秒が変わると、下で比べる時刻と 1 秒ずれる
        $this->freezeSecond();
        $event = TicketEvent::query()->create([
            'owner_id' => $this->hanako->id, 'group_id' => $this->camp->id, 'audience' => TicketEvent::AUDIENCE_GROUP, 'title' => '川の日',
            'status' => TicketEvent::STATUS_DRAFT, 'max_per_member' => 2,
        ]);
        $event->types()->create(['name' => '一般', 'price' => 0, 'sales_starts_at' => now()->addHours(3)]);
        $event->types()->create(['name' => '早割', 'price' => 0, 'sales_starts_at' => now()->addHour()]);
        $event->types()->create(['name' => '関係者', 'price' => 0, 'hidden' => true]);
        $event->update(['status' => TicketEvent::STATUS_OPEN]);
        $starts = now()->addHour()->startOfSecond();
        $this->assertSame([], $this->moments($this->taro, $this->camp));

        $this->travel(2)->hours();
        $row = $this->moments($this->taro, $this->camp)[0];
        $this->assertSame('「川の日」のチケットの販売が始まりました', $row['text']);
        $this->assertTrue($starts->equalTo($row['at']));

        // いったん止めて始め直しても、始まった時は変わらない
        $event->update(['status' => TicketEvent::STATUS_CLOSED]);
        $event->update(['status' => TicketEvent::STATUS_OPEN]);
        $this->assertSame($row['at'], $this->moments($this->taro, $this->camp)[0]['at']);

        $event->update(['status' => TicketEvent::STATUS_DRAFT]);
        $this->assertSame([], $this->moments($this->taro, $this->camp));
    }
}

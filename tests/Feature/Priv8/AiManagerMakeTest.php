<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\Actions\JoinDefaultGroups;
use App\Features\Group\GroupRole;
use App\Features\Priv8AiManager\GroupOperation;
use App\Features\Priv8Circulars\Circular;
use App\Features\Priv8Circulars\CircularNotice;
use App\Features\Priv8Forms\Form;
use App\Features\Priv8Maps\Map;
use App\Features\Priv8Site\SiteApps;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Tickets\TicketEvent;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** priv8: サーバーの中の管理人が、頼まれたアンケート・チケット・Stock のページ・マップを中身まで作る（priv8:kit:make） */
class AiManagerMakeTest extends TestCase
{
    use RefreshDatabase;

    private Member $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = Member::factory()->create(['name' => 'オーナー', 'admin_granted_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function make(string $kind, array $spec, ?Member $by = null, ?string $group = null): array
    {
        Artisan::call('priv8:kit:make', ['kind' => $kind, 'spec' => json_encode($spec), '--group' => $group,
            '--by' => (string) ($by ?? $this->owner)->id, '--actor' => 'ai-manager', '--json' => true]);

        return json_decode(Artisan::output(), true)['results'][0];
    }

    public function test_it_makes_a_form_that_people_can_answer_once(): void
    {
        $spec = ['title' => '希望の日', 'questions' => [
            ['type' => 'choice', 'title' => 'いつがよい？', 'options' => ['土曜', '日曜'], 'required' => true],
            ['type' => 'paragraph', 'title' => 'ひとこと'],
        ]];
        $result = $this->make('form', $spec);
        $form = Form::query()->sole();
        $this->assertSame('done', $result['outcome']);
        $this->assertStringContainsString("/forms/{$form->id}", $result['message']);
        $this->assertSame([$this->owner->id, Form::STATUS_OPEN, Form::SCOPE_MEMBERS], [(int) $form->owner_id, $form->status, $form->scope]);
        $this->assertSame(['土曜', '日曜'], $form->questionList()[0]['options']);
        $this->actingAs(Member::factory()->create())->get("/forms/{$form->id}")->assertOk();

        $this->assertSame('unchanged', $this->make('form', $spec)['outcome']);
        $this->assertSame(1, Form::query()->count());
        $this->assertSame(['make', 'make'], GroupOperation::query()->pluck('operation')->all());
    }

    public function test_it_sends_a_circular_only_for_those_who_may(): void
    {
        config(['priv8.circulars' => true]);
        Notification::fake();
        $sakura = Member::factory()->create();
        $spec = ['title' => '断水のお知らせ', 'content' => '土曜の 10 時から 12 時まで、水が止まります。'];

        $this->assertSame('refused', $this->make('circular', $spec, $sakura)['outcome']);
        $this->assertSame('refused', $this->make('circular', ['title' => '本文が無い'])['outcome']);
        $this->assertSame(0, Circular::query()->count());

        $result = $this->make('circular', $spec);
        $this->assertSame('done', $result['outcome']);
        $this->assertStringContainsString('/circulars/'.Circular::query()->sole()->id, $result['message']);
        Notification::assertSentToTimes($sakura, CircularNotice::class, 1);
        $this->assertSame('unchanged', $this->make('circular', $spec)['outcome']);
        Notification::assertSentToTimes($sakura, CircularNotice::class, 1);
    }

    public function test_it_writes_a_notice_as_a_topic_where_the_asking_member_may(): void
    {
        $sakura = Member::factory()->create();
        Artisan::call('priv8:group:create', ['name' => 'お知らせ', '--everyone' => true, '--by' => (string) $this->owner->id, '--actor' => 'ai-manager', '--json' => true]);
        $spec = ['title' => '排水管の清掃', 'content' => '来月の 10 日です。'];

        $this->assertSame('refused', $this->make('topic', $spec)['outcome']); // グループが要る
        $this->assertSame('refused', $this->make('topic', $spec, Member::factory()->create(), 'お知らせ')['outcome']); // 入っていない人
        $result = $this->make('topic', $spec, group: 'お知らせ');
        $topic = GroupTopic::query()->sole();
        $this->assertSame(['done', $this->owner->id], [$result['outcome'], (int) $topic->member_id]);
        $this->assertStringContainsString("/topics/{$topic->id}", $result['message']);
        $this->assertSame('unchanged', $this->make('topic', $spec, group: 'お知らせ')['outcome']);
        $this->actingAs($sakura)->get("/topics/{$topic->id}")->assertOk();
    }

    /** 2026-12-30 の点検: Stock のページが白紙に見え、お知らせのリンクは行き先が無かった */
    public function test_a_page_never_looks_blank_and_a_notice_links_to_it(): void
    {
        Artisan::call('priv8:group:create', ['name' => 'お知らせ', '--everyone' => true, '--by' => (string) $this->owner->id, '--actor' => 'ai-manager', '--json' => true]);
        $page = $this->make('stock', ['title' => '寄付の使いみち', 'content' => "== 寄付の使いみち ==\n\n去年の実績です。\n\n=== 去年 ===\n* 修理：**412,300 円**"]);
        $this->assertStringContainsString('SNS の参加者だけ', $page['message']);
        $source = StockPage::query()->where('title', '寄付の使いみち')->sole()->content;
        $this->assertSame("去年の実績です。\n\n=== 去年 ===\n* 修理：'''412,300 円'''", $source);
        // 題と少し違う見出しが 1 つだけでも、畳まれて白紙に見えないように。見出しが並ぶページはそのまま
        $source = fn (string $title): string => StockPage::query()->where('title', $title)->sole()->content;
        $this->make('stock', ['title' => '使いみち', 'content' => "== 2026年度 使いみち ==\n\n* 修理\n\n=== 内訳 ===\n* 部品"]);
        $this->make('stock', ['title' => '歩み', 'content' => "== 始まり ==\n5 人\n\n== いま ==\n23 基"]);
        $this->assertSame("'''2026年度 使いみち'''\n\n* 修理\n\n=== 内訳 ===\n* 部品", $source('使いみち'));
        $this->assertStringStartsWith('== 始まり ==', $source('歩み'));

        $this->make('topic', ['title' => '公開しました', 'content' => "**ご報告**\n[[寄付の使いみち]] と [[無いページ]]"], group: 'お知らせ');
        $this->assertSame("ご報告\n寄付の使いみち\n".url('/stock/'.rawurlencode('寄付の使いみち')).' と 無いページ', GroupTopic::query()->sole()->body);
    }

    public function test_a_form_in_a_group_says_who_sees_it_and_a_group_for_everyone_reaches_those_who_come_later(): void
    {
        $sakura = Member::factory()->create(['name' => 'さくら']);
        $create = fn (string $name, array $options = []): int => Artisan::call('priv8:group:create', ['name' => $name, '--by' => (string) $this->owner->id, '--actor' => 'ai-manager', '--json' => true] + $options);
        $spec = fn (string $title): array => ['title' => $title, 'questions' => [['type' => 'choice', 'title' => '出欠', 'options' => ['出席', '欠席']]]];

        $create('写真部');
        $this->assertStringContainsString('入っている 1 人だけ', $this->make('form', $spec('撮影会'), group: '写真部')['message']);

        $create('回覧板', ['--everyone' => true]);
        $board = Group::query()->where('name', '回覧板')->sole();
        $this->assertTrue($board->is_default);
        $this->assertTrue(GroupMember::query()->where(['group_id' => $board->id, 'member_id' => $sakura->id])->exists());
        $this->assertStringContainsString('全員に見えます', $this->make('form', $spec('総会の出欠'), group: '回覧板')['message']);
        $later = Member::factory()->create();
        app(JoinDefaultGroups::class)($later);
        $this->actingAs($later)->get('/forms/'.Form::query()->where('title', '総会の出欠')->sole()->id)->assertOk();

        // いまあるグループを、あとから全員のものにする・やめる
        $update = fn (string $on): int => Artisan::call('priv8:group:update', ['group' => '写真部', '--everyone' => $on, '--by' => (string) $this->owner->id, '--actor' => 'ai-manager', '--json' => true]);
        $update('on');
        $photo = Group::query()->where('name', '写真部')->sole();
        $this->assertSame([true, 3], [$photo->is_default, $photo->members()->count()]);
        $update('off');
        $this->assertSame([false, 3], [$photo->refresh()->is_default, $photo->members()->count()]);
    }

    public function test_a_hidden_room_is_never_for_everyone(): void
    {
        config(['priv8.secret_room' => true]);
        Artisan::call('priv8:group:create', ['name' => '理事会', '--secret' => true, '--everyone' => true, '--by' => (string) $this->owner->id, '--actor' => 'ai-manager', '--json' => true]);
        $this->assertSame(0, Group::query()->where('name', '理事会')->count());
    }

    public function test_the_first_page_of_the_stock_leads_to_what_was_made(): void
    {
        $this->make('stock', ['title' => 'お知らせ掲示板', 'content' => '== お知らせ ==']);
        $main = StockPage::query()->where('title', 'メインページ')->sole();
        $this->assertStringContainsString('[[お知らせ掲示板]]', $main->content);
        $this->make('stock', ['title' => 'ゴミの日', 'content' => '月・木']);
        $this->assertStringNotContainsString('ゴミの日', $main->refresh()->content);
    }

    public function test_a_form_without_a_question_leaves_nothing_behind(): void
    {
        $this->assertSame('refused', $this->make('form', ['title' => '空'])['outcome']);
        $this->assertSame('refused', $this->make('form', ['title' => '選べない', 'questions' => [['type' => 'choice', 'title' => 'どれ？']]])['outcome']);
        $this->assertSame(0, Form::query()->count());
    }

    public function test_it_opens_free_tickets_and_keeps_paid_ones_as_a_draft(): void
    {
        config(['priv8.payjp' => []]);
        $free = $this->make('tickets', ['title' => 'ものづくりの日', 'starts_at' => '2027-01-10T10:00', 'types' => [['name' => '参加', 'price' => 0, 'capacity' => 20]]]);
        $this->assertSame('done', $free['outcome']);
        $event = TicketEvent::query()->where('title', 'ものづくりの日')->sole();
        $this->assertSame([TicketEvent::STATUS_OPEN, 20, 0], [$event->status, $event->types()->sole()->capacity, $event->types()->sole()->price]);
        $this->assertSame('2027-01-10 10:00', $event->starts_at->setTimezone(config('app.timezone'))->format('Y-m-d H:i'));

        $this->make('tickets', ['title' => '有料の日', 'types' => [['name' => '一般', 'price' => 1000]]]);
        $this->assertSame(TicketEvent::STATUS_DRAFT, TicketEvent::query()->where('title', '有料の日')->sole()->refresh()->status);
    }

    public function test_it_follows_what_the_asking_member_may_do(): void
    {
        $member = Member::factory()->create();
        $types = [['name' => '参加', 'price' => 0]];
        $this->assertSame('refused', $this->make('tickets', ['title' => 'だれかの催し', 'types' => $types], $member)['outcome']);
        $group = Group::factory()->create(['name' => 'ものづくり部']);
        $this->assertSame('refused', $this->make('form', ['title' => '部の希望', 'questions' => [['type' => 'short', 'title' => '希望']]], $member, 'ものづくり部')['outcome']);
        $this->assertSame('refused', $this->make('map', ['title' => '部の地図'], $member, 'ものづくり部')['outcome']);
        $this->assertSame([0, 0, 0], [TicketEvent::query()->count(), Form::query()->count(), Map::query()->count()]);

        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $member->id]);
        $this->assertSame('done', $this->make('form', ['title' => '部の希望', 'questions' => [['type' => 'short', 'title' => '希望']]], $member, 'ものづくり部')['outcome']);
        $this->assertSame([Form::SCOPE_GROUP, $group->id], [Form::query()->sole()->scope, (int) Form::query()->sole()->group_id]);
    }

    public function test_it_makes_a_stock_page_but_never_writes_over_one(): void
    {
        $this->assertSame('done', $this->make('stock', ['title' => '参加の手引き', 'content' => "== 持ち物 ==\n* 軍手"])['outcome']);
        $this->assertSame('unchanged', $this->make('stock', ['title' => '参加の手引き', 'content' => '別の本文'])['outcome']);
        $this->assertStringContainsString('軍手', (string) StockPage::query()->where('title', '参加の手引き')->sole()->content);
    }

    public function test_it_makes_a_map_at_the_given_place(): void
    {
        $this->assertSame('done', $this->make('map', ['title' => '会場図', 'lat' => 35.7, 'lng' => 139.7])['outcome']);
        $this->assertEqualsWithDelta(35.7, Map::query()->sole()->center_lat, 1e-6);
        $this->assertSame('refused', $this->make('map', ['title' => '別の図', 'lat' => 35.7])['outcome']);
        config(['priv8.maps' => false]);
        $this->assertSame('refused', $this->make('map', ['title' => '切ったあと'])['outcome']);
        $this->assertSame(1, Map::query()->count());
    }

    public function test_an_app_put_away_comes_back_when_the_site_admin_asks_for_it(): void
    {
        config(['priv8.manager_apps' => true]);
        app(SiteApps::class)->put('ticket', false);
        $spec = ['title' => '集まり', 'types' => [['name' => '参加']]];
        $group = Group::factory()->create();
        $leader = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $leader->id, 'role' => GroupRole::Admin]);
        $this->assertSame('refused', $this->make('tickets', $spec, $leader, (string) $group->id)['outcome']);

        $this->assertSame('done', $this->make('tickets', $spec)['outcome']);
        $this->assertTrue(SiteApps::on('ticket'));
    }
}

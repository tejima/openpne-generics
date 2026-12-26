<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Features\Priv8AiManager\GroupOperation;
use App\Features\Priv8Forms\Form;
use App\Features\Priv8Maps\Map;
use App\Features\Priv8Site\SiteApps;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Tickets\TicketEvent;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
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
        $this->assertStringContainsString('軍手', (string) StockPage::query()->sole()->content);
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

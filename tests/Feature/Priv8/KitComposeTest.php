<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Features\Priv8Forms\Form;
use App\Features\Priv8Maps\Map;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockTitle;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** priv8: 入力欄から物を探して貼る・その場で作る（kit-insert、App\Features\Priv8Kit\KitComposeController） */
class KitComposeTest extends TestCase
{
    use RefreshDatabase;

    private Member $me;

    private Member $other;

    private Group $camp;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.kit_fusion' => true, 'priv8.forms' => true, 'priv8.maps' => true, 'priv8.stock' => true, 'priv8.tickets' => true]);
        Member::factory()->create();
        [$this->me, $this->other] = Member::factory()->count(2)->create();
        $this->camp = Group::factory()->create(['name' => 'センターキャンプ']);
        GroupMember::factory()->create(['group_id' => $this->camp->id, 'member_id' => $this->me->id, 'role' => GroupRole::Member]);
    }

    /** @param  array<string, mixed>  $over */
    private function form(array $over = []): Form
    {
        return Form::query()->create($over + ['owner_id' => $this->other->id, 'scope' => Form::SCOPE_MEMBERS, 'title' => '持ち物の相談', 'questions' => [], 'status' => Form::STATUS_OPEN]);
    }

    public function test_everything_is_a_404_while_the_setting_is_off(): void
    {
        config(['priv8.kit_fusion' => false]);

        $this->actingAs($this->me)->getJson('/kit/search?q=a')->assertNotFound();
        $this->actingAs($this->me)->getJson('/kit/create')->assertNotFound();
        $this->actingAs($this->me)->postJson('/kit/create', ['kind' => 'map', 'title' => '会場'])->assertNotFound();
        $this->assertSame(0, Map::query()->count());
    }

    public function test_search_finds_what_the_viewer_can_see_and_a_reader_could_open(): void
    {
        $hidden = Group::factory()->create();
        $seen = $this->form();
        $this->form(['title' => '持ち物（下書き）', 'owner_id' => $this->me->id, 'status' => Form::STATUS_DRAFT]);
        $this->form(['title' => '持ち物（ほかのグループ）', 'scope' => Form::SCOPE_GROUP, 'group_id' => $hidden->id]);
        $this->form(['title' => '別の話']);
        StockPage::query()->create(['title' => '持ち物リスト', 'scope' => 'members', 'content' => '']);

        $things = $this->actingAs($this->me)->getJson('/kit/search?q='.urlencode('持ち物'))->assertOk()->json('things');

        $this->assertSame(["/forms/{$seen->id}", StockTitle::url('持ち物リスト')], array_column($things, 'href'));
        $this->actingAs($this->me)->getJson('/kit/search?q=')->assertUnprocessable();
    }

    public function test_options_follow_the_apps_that_are_on_and_who_may_sell_tickets(): void
    {
        $this->actingAs($this->me)->getJson("/kit/create?group={$this->camp->id}")->assertExactJson(['kinds' => ['form', 'map', 'stock'], 'tickets' => false]);

        config(['priv8.maps' => false]);
        GroupMember::query()->where('member_id', $this->me->id)->update(['role' => GroupRole::Admin]);
        $this->actingAs($this->me)->getJson("/kit/create?group={$this->camp->id}")->assertExactJson(['kinds' => ['form', 'stock'], 'tickets' => true]);
        $this->actingAs($this->me)->postJson('/kit/create', ['kind' => 'map', 'title' => '会場'])->assertJsonValidationErrors('kind');
    }

    public function test_a_form_opens_at_once_for_the_group_without_ringing_everyone(): void
    {
        Notification::fake();
        GroupMember::factory()->create(['group_id' => $this->camp->id, 'member_id' => $this->other->id]);

        $card = $this->actingAs($this->me)->postJson('/kit/create', [
            'kind' => 'form', 'group' => $this->camp->id, 'title' => '何時に集まる？', 'options' => ['10時', '', '12時', '10時'], 'multiple' => true,
        ])->assertCreated()->json('card');

        $form = Form::query()->sole();
        $this->assertSame(['form', "/forms/{$form->id}", '何時に集まる？', 'open', $this->camp->id], [$card['kind'], $card['href'], $card['title'], $card['status'], $card['group']['id']]);
        $this->assertSame(['checkbox', '何時に集まる？', ['10時', '12時']], [$form->questionList()[0]['type'], $form->questionList()[0]['title'], $form->questionList()[0]['options']]);
        Notification::assertNothingSent();

        // 対象の人は、そのまま答えられる
        $id = $form->questionList()[0]['id'];
        $this->actingAs($this->other)->post("/forms/{$form->id}/respond", ['answers' => [$id => ['12時']]])->assertRedirect("/forms/{$form->id}?sent=1");
        // 受け付けを止めて始め直しても、公開のお知らせは出ない
        $this->actingAs($this->me)->post("/forms/{$form->id}/status", ['status' => 'closed']);
        $this->actingAs($this->me)->post("/forms/{$form->id}/status", ['status' => 'open']);
        Notification::assertNothingSent();
    }

    public function test_a_form_needs_two_different_options(): void
    {
        $this->actingAs($this->me)->postJson('/kit/create', ['kind' => 'form', 'title' => '行く？', 'options' => ['行く', '行く']])->assertJsonValidationErrors('options');
        $this->assertSame(0, Form::query()->count());
    }

    public function test_a_map_belongs_to_the_group_or_to_everyone(): void
    {
        $this->actingAs($this->me)->postJson('/kit/create', ['kind' => 'map', 'title' => '搬入', 'group' => $this->camp->id])->assertCreated()->assertJsonPath('card.group.id', $this->camp->id);
        $this->actingAs($this->me)->postJson('/kit/create', ['kind' => 'map', 'title' => '会場'])->assertCreated()->assertJsonPath('card.group', null);

        // 入っていないグループの名では作れない（だまって全員向けにもしない）
        $this->actingAs($this->other)->postJson('/kit/create', ['kind' => 'map', 'title' => 'よそ', 'group' => $this->camp->id])->assertJsonValidationErrors('group');
        $this->assertSame(2, Map::query()->count());
    }

    public function test_a_stock_page_is_made_but_never_overwritten(): void
    {
        $this->actingAs($this->me)->postJson('/kit/create', ['kind' => 'stock', 'title' => '搬入 手順', 'content' => "1. 着く\r\n2. 降ろす"])
            ->assertCreated()->assertJsonPath('card.title', '搬入 手順');
        $page = StockPage::query()->sole();
        $this->assertSame("1. 着く\n2. 降ろす", $page->content);

        $this->actingAs($this->other)->postJson('/kit/create', ['kind' => 'stock', 'title' => '搬入_手順', 'content' => '別の話'])->assertJsonValidationErrors('title');
        $this->actingAs($this->me)->postJson('/kit/create', ['kind' => 'stock', 'title' => '特別:検索', 'content' => 'x'])->assertJsonValidationErrors('title');
        $this->actingAs($this->me)->postJson('/kit/create', ['kind' => 'stock', 'title' => '空'])->assertJsonValidationErrors('content');
        $this->assertSame("1. 着く\n2. 降ろす", $page->refresh()->content);
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->postJson('/kit/create', ['kind' => 'map', 'title' => 'x'])->assertUnauthorized();
        $this->getJson('/kit/search?q=x')->assertUnauthorized();
    }
}

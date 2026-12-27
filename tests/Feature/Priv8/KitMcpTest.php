<?php

declare(strict_types=1);

namespace Tests\Feature\Priv8;

use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormResponse;
use App\Features\Priv8Forms\Mcp\AnswerFormTool;
use App\Features\Priv8Forms\Mcp\ListFormsTool;
use App\Features\Priv8Forms\Mcp\ReadFormResultsTool;
use App\Features\Priv8Forms\Mcp\ReadFormTool;
use App\Features\Priv8Kit\Mcp\KitTools;
use App\Features\Priv8Maps\Map;
use App\Features\Priv8Maps\MapFeature;
use App\Features\Priv8Maps\MapMemberPin;
use App\Features\Priv8Maps\MapNote;
use App\Features\Priv8Maps\Mcp\ListMapNotesTool;
use App\Features\Priv8Maps\Mcp\ListMapsTool;
use App\Features\Priv8Maps\Mcp\PostMapNoteTool;
use App\Features\Priv8Maps\Mcp\ReadMapTool;
use App\Features\Priv8Maps\Mcp\ReplyMapNoteTool;
use App\Features\Priv8Stock\Mcp\ListStockPagesTool;
use App\Features\Priv8Stock\Mcp\ReadStockPageTool;
use App\Features\Priv8Stock\Mcp\SaveStockPageTool;
use App\Features\Priv8Stock\StockPage;
use App\Features\Priv8Stock\StockPublicList;
use App\Features\Priv8Stock\StockRevision;
use App\Features\Priv8Tickets\Mcp\ListMyTicketsTool;
use App\Features\Priv8Tickets\Mcp\ListTicketEventsTool;
use App\Features\Priv8Tickets\Mcp\ReadTicketEventTool;
use App\Features\Priv8Tickets\Ticket;
use App\Features\Priv8Tickets\TicketEvent;
use App\Features\Priv8Tickets\TicketOrder;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Mcp\McpTestCase;
use Tests\Feature\Priv8\Support\PriorToOutputSchemas;

/** priv8: Stock・Form・Map・チケットの MCP の道具（kit-mcp、App\Features\Priv8Kit\Mcp\KitTools）。 */
class KitMcpTest extends McpTestCase
{
    use PriorToOutputSchemas;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.kit_mcp' => true]);
    }

    private function actAs(Member $member, bool $write = true): void
    {
        Sanctum::actingAs($member, $write ? [McpAbilities::READ, McpAbilities::WRITE] : [McpAbilities::READ]);
    }

    /** @param  array<string, mixed>  $over */
    private function form(Member $owner, array $over = []): Form
    {
        return Form::query()->create([
            'owner_id' => $owner->id,
            'scope' => Form::SCOPE_MEMBERS,
            'title' => '持ち物アンケート',
            'status' => Form::STATUS_OPEN,
            'allow_edit' => true,
            'questions' => [
                ['id' => 'q1', 'type' => 'choice', 'title' => '参加', 'description' => '', 'required' => true, 'options' => ['行く', '行かない'], 'other' => true],
                ['id' => 'q2', 'type' => 'checkbox', 'title' => '道具', 'description' => '', 'required' => false, 'options' => ['テント', '寝袋'], 'other' => false],
                ['id' => 'q3', 'type' => 'scale', 'title' => '楽しみ', 'description' => '', 'required' => false, 'min' => 1, 'max' => 5, 'minLabel' => '', 'maxLabel' => ''],
            ],
            ...$over,
        ]);
    }

    /** @param  array<string, mixed>  $over */
    private function map(Member $owner, array $over = []): Map
    {
        return Map::query()->create([
            'owner_id' => $owner->id, 'title' => '会場', 'scope' => Map::SCOPE_MEMBERS,
            'center_lat' => 36.5, 'center_lng' => 138.5, 'zoom' => 18,
            ...$over,
        ]);
    }

    public function test_the_tools_are_hidden_until_the_setting_is_on_and_each_leaves_with_its_feature(): void
    {
        $headers = ['Authorization' => 'Bearer '.$this->token(Member::factory()->create())];
        $names = fn () => collect($this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $headers)->assertOk()->json('result.tools'))->pluck('name');

        config(['priv8.kit_mcp' => false]);
        $off = $names();
        $this->assertFalse($off->contains('list-stock-pages'));

        config(['priv8.kit_mcp' => true]);
        $on = $names();
        $this->assertCount($off->count() + count(KitTools::ALL), $on);
        $this->assertSame($on->count(), $on->unique()->count());

        config(['priv8.stock' => false, 'priv8.forms' => false, 'priv8.maps' => false, 'priv8.tickets' => false]);
        // 残るのは Flow の道具だけ
        $this->assertEqualsCanonicalizing(['search-talk'], $names()->diff($off)->values()->all());
    }

    public function test_every_writing_tool_refuses_a_read_only_token(): void
    {
        $me = Member::factory()->create();
        $form = $this->form($me);
        $note = MapNote::query()->create(['map_id' => $this->map($me)->id, 'member_id' => $me->id, 'lat' => 36, 'lng' => 138, 'body' => 'x']);
        $this->actAs($me, write: false);

        OpenPneServer::tool(SaveStockPageTool::class, ['title' => 'A', 'content' => 'a'])->assertHasErrors(['may only read']);
        OpenPneServer::tool(AnswerFormTool::class, ['form_id' => $form->id, 'answers' => [['question_id' => 'q1', 'value' => '行く']]])->assertHasErrors(['may only read']);
        OpenPneServer::tool(PostMapNoteTool::class, ['map_id' => $note->map_id, 'lat' => 36, 'lng' => 138, 'body' => 'x'])->assertHasErrors(['may only read']);
        OpenPneServer::tool(ReplyMapNoteTool::class, ['note_id' => $note->id, 'body' => 'x'])->assertHasErrors(['may only read']);

        $this->assertSame([0, 0, 1, 0], [StockPage::query()->count(), FormResponse::query()->count(), MapNote::query()->count(), $note->replies()->count()]);
    }

    public function test_a_stock_page_is_made_searched_read_and_edited(): void
    {
        $me = Member::factory()->create();
        $this->actAs($me);

        OpenPneServer::tool(SaveStockPageTool::class, ['title' => 'ゴミ_の分別', 'content' => "== 燃える ==\n生ゴミは持ち帰る\n", 'summary' => '作った'])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('page.title', 'ゴミ の分別')->where('page.visibility', 'members')->where('page.created', true)->etc());
        $first = (int) StockPage::query()->sole()->latest_revision_id;

        OpenPneServer::tool(ListStockPagesTool::class, ['query' => '生ゴミ'])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json->has('pages', 1)->where('pages.0.snippet', fn ($s) => str_contains($s, '生ゴミは持ち帰る'))->where('truncated', false));
        OpenPneServer::tool(ReadStockPageTool::class, ['title' => 'ゴミ の分別'])
            ->assertStructuredContent(fn ($json) => $json->where('page.revisionId', $first)->where('page.content', "== 燃える ==\n生ゴミは持ち帰る")->where('page.lastEditedBy.memberId', $me->id)->etc());

        // 版を渡さない置き換えは断る。追記は版が要らない
        OpenPneServer::tool(SaveStockPageTool::class, ['title' => 'ゴミ の分別', 'content' => '消す'])->assertHasErrors(['already exists']);
        OpenPneServer::tool(SaveStockPageTool::class, ['title' => 'ゴミ の分別', 'content' => '== 缶 ==', 'mode' => 'append'])->assertOk();
        $this->assertSame("== 燃える ==\n生ゴミは持ち帰る\n\n== 缶 ==", StockPage::query()->sole()->content);

        // 古い版からの置き換えは競合
        OpenPneServer::tool(SaveStockPageTool::class, ['title' => 'ゴミ の分別', 'content' => '上書き', 'revision_id' => $first])->assertHasErrors(['someone saved this page']);
        OpenPneServer::tool(SaveStockPageTool::class, ['title' => 'ゴミ の分別', 'content' => '上書き', 'revision_id' => (int) StockPage::query()->sole()->latest_revision_id])->assertOk();
        $this->assertSame('上書き', StockPage::query()->sole()->content);
        $this->assertSame([$me->id], StockRevision::query()->distinct()->pluck('member_id')->all());

        OpenPneServer::tool(SaveStockPageTool::class, ['title' => '特別:検索', 'content' => 'x'])->assertHasErrors(['cannot be used']);
        OpenPneServer::tool(ReadStockPageTool::class, ['title' => '無い'])->assertHasErrors(['No such Stock page']);
    }

    public function test_a_stock_redirect_names_its_target_and_editing_keeps_the_visibility(): void
    {
        $me = Member::factory()->create();
        $page = StockPage::query()->create(['title' => '旧', 'content' => '#REDIRECT [[新]]']);
        $page->update(['latest_revision_id' => StockRevision::query()->create(['page_id' => $page->id, 'content' => $page->content, 'summary' => '', 'size' => 1])->id]);
        StockPublicList::set($me, $page, true);
        $this->actAs($me);

        OpenPneServer::tool(ReadStockPageTool::class, ['title' => '旧'])
            ->assertStructuredContent(fn ($json) => $json->where('page.redirectTo', '新')->where('page.lastEditedBy', null)->etc());
        OpenPneServer::tool(SaveStockPageTool::class, ['title' => '旧', 'content' => '追記', 'mode' => 'append'])->assertOk();
        $this->assertTrue(StockPublicList::isPublic($page));
    }

    public function test_an_ai_can_take_a_page_off_the_public_list_but_not_put_one_on(): void
    {
        $me = Member::factory()->create();
        $page = StockPage::query()->create(['title' => '内輪', 'content' => 'メモ']);
        $this->actAs($me);

        OpenPneServer::tool(SaveStockPageTool::class, ['title' => StockPublicList::TITLE, 'content' => '* [[内輪]]'])->assertHasErrors(['Only a person may do that']);
        $this->assertFalse(StockPublicList::isPublic($page));

        StockPublicList::set($me, $page, true);
        $revision = (int) StockPublicList::page()?->latest_revision_id;
        OpenPneServer::tool(SaveStockPageTool::class, ['title' => StockPublicList::TITLE, 'content' => 'なし', 'revision_id' => $revision])->assertOk();
        $this->assertFalse(StockPublicList::isPublic($page));
    }

    public function test_a_form_is_listed_read_answered_and_answered_again(): void
    {
        $owner = Member::factory()->create();
        $me = Member::factory()->create();
        $form = $this->form($owner, ['show_summary' => true]);
        $this->form($owner, ['title' => '下書き', 'status' => Form::STATUS_DRAFT]);
        $this->actAs($me);

        OpenPneServer::tool(ListFormsTool::class)
            ->assertStructuredContent(fn ($json) => $json->has('addressedToMe', 1)->where('addressedToMe.0.formId', $form->id)->where('addressedToMe.0.answered', false)->where('mine', []));
        OpenPneServer::tool(ReadFormTool::class, ['form_id' => $form->id])
            ->assertStructuredContent(fn ($json) => $json->has('form.questions', 3)->where('form.canAnswer', true)->where('form.canSeeResults', false)->where('form.myAnswer', null)->etc());
        OpenPneServer::tool(ReadFormResultsTool::class, ['form_id' => $form->id])->assertHasErrors(['not shown to you']);

        OpenPneServer::tool(AnswerFormTool::class, ['form_id' => $form->id, 'answers' => [
            ['question_id' => 'q1', 'value' => '行く'],
            ['question_id' => 'q2', 'values' => ['寝袋', 'テント']],
            ['question_id' => 'q3', 'value' => '4'],
        ]])->assertOk();
        $this->assertSame(['q1' => '行く', 'q2' => ['テント', '寝袋'], 'q3' => 4], FormResponse::query()->sole()->values());

        OpenPneServer::tool(ReadFormResultsTool::class, ['form_id' => $form->id])
            ->assertStructuredContent(fn ($json) => $json->where('responseCount', 1)->where('questions.0.counts.0', ['label' => '行く', 'count' => 1])->etc());

        // 二度目は丸ごと書き直し
        OpenPneServer::tool(AnswerFormTool::class, ['form_id' => $form->id, 'answers' => [['question_id' => 'q1', 'other' => '迷っている']]])->assertOk();
        $response = FormResponse::query()->sole();
        $this->assertSame([$me->id, [], ['q1' => '迷っている']], [$response->member_id, $response->values(), $response->others()]);

        $form->update(['allow_edit' => false]);
        OpenPneServer::tool(AnswerFormTool::class, ['form_id' => $form->id, 'answers' => [['question_id' => 'q1', 'value' => '行く']]])->assertHasErrors(['もう回答しています']);
    }

    public function test_a_form_with_limited_places_tells_the_limit_and_the_words_after_answering(): void
    {
        config(['priv8.form_finish' => true]);
        [$owner, $a, $b] = Member::factory()->count(3)->create();
        $form = $this->form($owner, ['response_limit' => 1, 'thanks' => '9 時に入口へ']);
        $send = fn () => OpenPneServer::tool(AnswerFormTool::class, ['form_id' => $form->id, 'answers' => [['question_id' => 'q1', 'value' => '行く']]]);

        $this->actAs($a);
        OpenPneServer::tool(ReadFormTool::class, ['form_id' => $form->id])
            ->assertStructuredContent(fn ($json) => $json->where('form.answerLimit', 1)->where('form.placesLeft', 1)->where('form.messageAfterAnswer', null)->etc());
        $send()->assertStructuredContent(fn ($json) => $json->where('messageAfterAnswer', '9 時に入口へ')->etc());
        $send()->assertOk();
        $this->actAs($b);
        $send()->assertHasErrors(['This form is full']);
    }

    public function test_a_form_refuses_answers_that_do_not_fit_and_forms_that_are_not_yours(): void
    {
        $owner = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $owner->id]);
        $form = $this->form($owner);
        $hidden = $this->form($owner, ['scope' => Form::SCOPE_GROUP, 'group_id' => $group->id]);
        $closed = $this->form($owner, ['status' => Form::STATUS_CLOSED]);
        $this->actAs(Member::factory()->create());
        $answer = fn (Form $f, array $row) => OpenPneServer::tool(AnswerFormTool::class, ['form_id' => $f->id, 'answers' => [$row]]);

        $answer($form, ['question_id' => 'q1', 'value' => 'たぶん'])->assertHasErrors(['Question q1 (参加): 選択肢から選んでください']);
        $answer($form, ['question_id' => 'q2', 'values' => ['テント']])->assertHasErrors(['Question q1 (参加): この質問は回答が必要です']);
        $answer($form, ['question_id' => 'q9', 'value' => 'x'])->assertHasErrors(['no question']);
        $answer($form, ['question_id' => 'q2', 'value' => 'テント'])->assertHasErrors(['give values']);
        $answer($form, ['question_id' => 'q3', 'value' => '3', 'other' => 'x'])->assertHasErrors(['no free-text other']);
        $answer($closed, ['question_id' => 'q1', 'value' => '行く'])->assertHasErrors(['not taking your answer']);
        $answer($hidden, ['question_id' => 'q1', 'value' => '行く'])->assertHasErrors(['No such form']);
        OpenPneServer::tool(ReadFormTool::class, ['form_id' => $hidden->id])->assertHasErrors(['No such form']);
        OpenPneServer::tool(ReadFormResultsTool::class, ['form_id' => $hidden->id])->assertHasErrors(['No such form']);
        $this->assertSame(0, FormResponse::query()->count());
    }

    public function test_an_ai_account_answers_a_named_form_but_not_an_anonymous_one(): void
    {
        $owner = Member::factory()->create();
        $person = Member::factory()->create();
        $ai = Member::factory()->aiAccount($person)->create();
        $named = $this->form($owner);
        $anonymous = $this->form($owner, ['anonymous' => true]);
        $answer = fn (Form $f) => OpenPneServer::tool(AnswerFormTool::class, ['form_id' => $f->id, 'answers' => [['question_id' => 'q1', 'value' => '行く']]]);

        $this->actAs($ai);
        OpenPneServer::tool(ReadFormTool::class, ['form_id' => $anonymous->id])->assertStructuredContent(fn ($json) => $json->where('form.canAnswer', false)->etc());
        $answer($anonymous)->assertHasErrors(['AI account may not answer']);
        $answer($named)->assertOk();

        // 人は匿名のアンケートにも答えられる
        $this->actAs($person);
        $answer($anonymous)->assertOk();
        $this->assertSame([[$named->id, $ai->id], [$anonymous->id, $person->id]], FormResponse::query()->orderBy('id')->get()->map(fn ($r) => [$r->form_id, $r->member_id])->all());
    }

    public function test_a_map_is_read_with_its_places_and_pins(): void
    {
        $owner = Member::factory()->create();
        $me = Member::factory()->create();
        $map = $this->map($owner);
        $this->map($owner, ['title' => '別の人の', 'scope' => Map::SCOPE_GROUP, 'group_id' => Group::factory()->create()->id]);
        MapFeature::query()->create(['map_id' => $map->id, 'kind' => 'polygon', 'name' => '受付', 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[138, 36], [140, 36], [140, 38], [138, 36]]]]]);
        MapFeature::query()->create(['map_id' => $map->id, 'kind' => 'point', 'name' => '水場', 'description' => '飲める', 'geometry' => ['type' => 'Point', 'coordinates' => [138.5, 36.5]]]);
        MapMemberPin::query()->create(['map_id' => $map->id, 'member_id' => $owner->id, 'lat' => 36.1, 'lng' => 138.1]);
        MapNote::query()->create(['map_id' => $map->id, 'member_id' => $owner->id, 'lat' => 36, 'lng' => 138, 'body' => '済み', 'resolved_at' => now()]);
        $this->actAs($me, write: false);

        OpenPneServer::tool(ListMapsTool::class)
            ->assertStructuredContent(fn ($json) => $json->has('maps', 1)->where('maps.0.mapId', $map->id)->where('maps.0.placeCount', 2)->where('maps.0.openNoteCount', 0));
        OpenPneServer::tool(ReadMapTool::class, ['map_id' => $map->id])
            ->assertStructuredContent(fn ($json) => $json
                ->has('places', 2)
                ->where('places.0.lat', fn ($v) => (float) $v === 37.0)
                ->where('places.0.lng', fn ($v) => (float) $v === 139.0)
                ->where('memberPins.0.memberId', $owner->id)
                ->where('map.imageBounds', null)
                ->where('placesTruncated', false)
                ->etc());
        OpenPneServer::tool(ReadMapTool::class, ['map_id' => $map->id, 'query' => '飲める'])
            ->assertStructuredContent(fn ($json) => $json->has('places', 1)->where('places.0.name', '水場')->etc());

        // query はそのマップの中だけを探す
        $other = $this->map($owner, ['title' => '空']);
        OpenPneServer::tool(ReadMapTool::class, ['map_id' => $other->id, 'query' => '飲める'])
            ->assertStructuredContent(fn ($json) => $json->where('places', [])->etc());
    }

    public function test_notes_are_posted_replied_to_and_listed(): void
    {
        config(['priv8.map_note_social' => true]);
        $owner = Member::factory()->create();
        $me = Member::factory()->create();
        $map = $this->map($owner);
        $theirs = MapNote::query()->create(['map_id' => $map->id, 'member_id' => $owner->id, 'lat' => 36, 'lng' => 138, 'body' => '暗い']);
        $this->actAs($me);

        OpenPneServer::tool(PostMapNoteTool::class, ['map_id' => $map->id, 'lat' => 36.5, 'lng' => 138.5, 'body' => ' 段差あり '])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('note.body', '段差あり')->where('note.author.memberId', $me->id)->where('note.replies', [])->etc());
        OpenPneServer::tool(PostMapNoteTool::class, ['map_id' => $map->id, 'lat' => 36.5, 'lng' => 138.5, 'body' => '  '])->assertHasErrors();

        OpenPneServer::tool(ReplyMapNoteTool::class, ['note_id' => $theirs->id, 'body' => '灯りを足します'])
            ->assertStructuredContent(fn ($json) => $json->where('note.replies.0.body', '灯りを足します')->etc());
        // 画面から返信したときと同じく、貼った人に届く
        $this->assertSame(1, $owner->unreadNotifications()->count());

        $theirs->update(['resolved_at' => now()]);
        OpenPneServer::tool(ListMapNotesTool::class, ['map_id' => $map->id])->assertStructuredContent(fn ($json) => $json->has('notes', 1)->where('truncated', false)->etc());
        OpenPneServer::tool(ListMapNotesTool::class, ['map_id' => $map->id, 'include_resolved' => true])->assertStructuredContent(fn ($json) => $json->has('notes', 2)->etc());
    }

    public function test_a_note_on_a_picture_map_has_to_land_on_the_picture(): void
    {
        $me = Member::factory()->create();
        $map = $this->map($me);
        $this->actingAs($me)->post("/map/{$map->id}/background", ['image' => UploadedFile::fake()->image('plan.png', 400, 300)], ['Accept' => 'application/json'])->assertCreated();
        $this->actAs($me);

        OpenPneServer::tool(ReadMapTool::class, ['map_id' => $map->id])
            ->assertStructuredContent(fn ($json) => $json->where('map.imageBounds', fn ($b) => collect($b)->map(fn ($v) => (float) $v)->all() === ['south' => -75.0, 'north' => 0.0, 'west' => 0.0, 'east' => 100.0])->etc());
        OpenPneServer::tool(PostMapNoteTool::class, ['map_id' => $map->id, 'lat' => 36.5, 'lng' => 50, 'body' => 'x'])->assertHasErrors(['off the picture']);
        OpenPneServer::tool(PostMapNoteTool::class, ['map_id' => $map->id, 'lat' => -37.5, 'lng' => 50, 'body' => 'x'])->assertOk();
    }

    public function test_a_map_you_cannot_see_takes_no_notes(): void
    {
        $owner = Member::factory()->create();
        $map = $this->map($owner, ['scope' => Map::SCOPE_GROUP, 'group_id' => Group::factory()->create()->id]);
        $note = MapNote::query()->create(['map_id' => $map->id, 'member_id' => $owner->id, 'lat' => 36, 'lng' => 138, 'body' => '秘密']);
        $this->actAs(Member::factory()->create());

        OpenPneServer::tool(ReadMapTool::class, ['map_id' => $map->id])->assertHasErrors(['No such map']);
        OpenPneServer::tool(ListMapNotesTool::class, ['map_id' => $map->id])->assertHasErrors(['No such map']);
        OpenPneServer::tool(PostMapNoteTool::class, ['map_id' => $map->id, 'lat' => 36, 'lng' => 138, 'body' => 'x'])->assertHasErrors(['No such map']);
        OpenPneServer::tool(ReplyMapNoteTool::class, ['note_id' => $note->id, 'body' => 'x'])->assertHasErrors(['No such map']);
        $this->assertSame([1, 0], [MapNote::query()->count(), $note->replies()->count()]);
    }

    public function test_tickets_can_be_looked_at_without_the_code_and_drafts_stay_hidden(): void
    {
        $owner = Member::factory()->create();
        $me = Member::factory()->create();
        $event = TicketEvent::query()->create(['owner_id' => $owner->id, 'title' => 'まつり 2027', 'status' => TicketEvent::STATUS_OPEN, 'audience' => TicketEvent::AUDIENCE_MEMBERS, 'max_per_member' => 4, 'agreements' => ['転売しない']]);
        $draft = TicketEvent::query()->create(['owner_id' => $owner->id, 'title' => '下書き', 'status' => TicketEvent::STATUS_DRAFT, 'audience' => TicketEvent::AUDIENCE_MEMBERS, 'max_per_member' => 4]);
        $type = $event->types()->create(['name' => '一般', 'price' => 10000, 'capacity' => 3, 'sort' => 0]);
        $event->types()->create(['name' => '関係者', 'price' => 0, 'hidden' => true, 'sort' => 1]);
        foreach ([$me, $owner] as $buyer) {
            $order = TicketOrder::query()->create(['event_id' => $event->id, 'member_id' => $buyer->id, 'status' => TicketOrder::STATUS_PAID, 'amount' => 10000]);
            Ticket::query()->create(['order_id' => $order->id, 'event_id' => $event->id, 'ticket_type_id' => $type->id, 'member_id' => $buyer->id, 'code' => Ticket::newCode(), 'price' => 10000, 'status' => Ticket::STATUS_VALID]);
        }
        $this->actAs($me, write: false);

        OpenPneServer::tool(ListTicketEventsTool::class)->assertStructuredContent(fn ($json) => $json->has('events', 1)->where('events.0.eventId', $event->id));
        OpenPneServer::tool(ReadTicketEventTool::class, ['event_id' => $event->id])
            ->assertStructuredContent(fn ($json) => $json->has('event.ticketTypes', 1)->where('event.ticketTypes.0.remaining', 1)->where('event.ticketTypes.0.saleState', 'on_sale')->where('event.canBuyOnTheWeb', true)->etc());
        OpenPneServer::tool(ReadTicketEventTool::class, ['event_id' => $draft->id])->assertHasErrors(['No such ticket event']);

        OpenPneServer::tool(ListMyTicketsTool::class)
            ->assertStructuredContent(fn ($json) => $json->has('tickets', 1)->where('tickets.0.type', '一般')->missing('tickets.0.code')->etc())
            ->assertDontSee((string) Ticket::query()->where('member_id', $me->id)->value('code'));
    }
}

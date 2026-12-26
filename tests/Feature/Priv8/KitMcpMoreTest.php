<?php

declare(strict_types=1);

namespace Tests\Feature\Priv8;

use App\Features\Priv8Flow\Mcp\SearchTalkTool;
use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\Mcp\SaveFormTool;
use App\Features\Priv8Forms\Mcp\SetFormStatusTool;
use App\Features\Priv8Maps\Map;
use App\Features\Priv8Maps\MapChange;
use App\Features\Priv8Maps\MapFeature;
use App\Features\Priv8Maps\MapNote;
use App\Features\Priv8Maps\Mcp\CreateMapTool;
use App\Features\Priv8Maps\Mcp\DeleteMapFeatureTool;
use App\Features\Priv8Maps\Mcp\ResolveMapNoteTool;
use App\Features\Priv8Maps\Mcp\SaveMapFeatureTool;
use App\Features\Priv8Stock\Mcp\MoveStockPageTool;
use App\Features\Priv8Stock\Mcp\SaveStockPageTool;
use App\Features\Priv8Stock\StockPage;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Mcp\McpTestCase;
use Tests\Feature\Priv8\Support\PriorToOutputSchemas;

/** priv8-mcp: ジェネリックアプリの、画面でできる操作の残り（Form を作る・Map を作る・Stock を移す・Flow を探す）。 */
class KitMcpMoreTest extends McpTestCase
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

    public function test_every_new_writing_tool_refuses_a_read_only_token(): void
    {
        $me = Member::factory()->create();
        $this->actAs($me, write: false);

        OpenPneServer::tool(SaveFormTool::class, ['title' => 'x'])->assertHasErrors(['may only read']);
        OpenPneServer::tool(CreateMapTool::class, ['title' => 'x'])->assertHasErrors(['may only read']);
        OpenPneServer::tool(MoveStockPageTool::class, ['from' => 'a', 'to' => 'b'])->assertHasErrors(['may only read']);

        $this->assertSame([0, 0], [Form::query()->count(), Map::query()->count()]);
    }

    public function test_a_form_is_made_edited_and_opened_by_its_owner_only(): void
    {
        $me = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $me->id]);
        $this->actAs($me);

        $made = OpenPneServer::tool(SaveFormTool::class, [
            'title' => '持ち物', 'group_id' => $group->id,
            'questions' => [['type' => 'choice', 'title' => '行く？', 'options' => ['行く', '行かない'], 'required' => true]],
        ])->assertOk()->assertStructuredContent(fn ($json) => $json
            ->where('form.created', true)->where('form.status', 'draft')->where('form.audience', 'group')->where('form.groupId', $group->id)
            ->where('form.questions.0.title', '行く？')->has('form.questions', 1)->etc());
        $form = Form::query()->sole();
        $questionId = $form->questionList()[0]['id'];
        $version = (int) $form->version;

        // 渡した項目だけが変わる。質問の id を渡せば同じ質問のまま
        OpenPneServer::tool(SaveFormTool::class, ['form_id' => $form->id, 'version' => $version, 'description' => '前の日までに'])->assertOk();
        $form->refresh();
        $this->assertSame(['持ち物', '前の日までに', $questionId], [$form->title, $form->description, $form->questionList()[0]['id']]);
        OpenPneServer::tool(SaveFormTool::class, ['form_id' => $form->id, 'version' => $version, 'title' => '古い版'])->assertHasErrors(['Someone saved this form']);

        OpenPneServer::tool(SetFormStatusTool::class, ['form_id' => $form->id, 'status' => 'open'])
            ->assertOk()->assertStructuredContent(fn ($json) => $json->where('form.status', 'open')->etc());

        // 作った人でなければ直せない（見えても）
        $this->actAs(tap(Member::factory()->create(), fn (Member $m) => GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $m->id])));
        OpenPneServer::tool(SaveFormTool::class, ['form_id' => $form->id, 'version' => (int) $form->refresh()->version, 'title' => 'x'])->assertHasErrors(['No such form']);
        OpenPneServer::tool(SetFormStatusTool::class, ['form_id' => $form->id, 'status' => 'closed'])->assertHasErrors(['No such form']);
        $this->assertSame(Form::STATUS_OPEN, $form->refresh()->status);
    }

    public function test_a_form_with_nothing_to_answer_does_not_open_and_a_foreign_group_is_refused(): void
    {
        $me = Member::factory()->create();
        $this->actAs($me);

        OpenPneServer::tool(SaveFormTool::class, ['title' => 'x', 'audience' => 'group', 'group_id' => Group::factory()->create()->id])->assertHasErrors(['参加しているグループ']);
        $this->assertSame(0, Form::query()->count());

        OpenPneServer::tool(SaveFormTool::class, ['title' => '見出しだけ', 'questions' => [['type' => 'section', 'title' => 'はじめに']]])->assertOk();
        OpenPneServer::tool(SetFormStatusTool::class, ['form_id' => Form::query()->sole()->id, 'status' => 'open'])->assertHasErrors(['答える質問']);
    }

    public function test_a_map_is_made_and_places_are_added_moved_and_removed(): void
    {
        $me = Member::factory()->create();
        $this->actAs($me);

        OpenPneServer::tool(CreateMapTool::class, ['title' => '会場'])
            ->assertOk()->assertStructuredContent(fn ($json) => $json->where('map.title', '会場')->where('map.audience', 'members')->etc());
        $map = Map::query()->sole();

        OpenPneServer::tool(SaveMapFeatureTool::class, ['map_id' => $map->id, 'kind' => 'point', 'points' => [['lat' => 36.5, 'lng' => 138.5]], 'name' => '受付'])
            ->assertOk()->assertStructuredContent(fn ($json) => $json->where('place.name', '受付')->where('place.lat', 36.5)->where('place.lng', 138.5)->etc());
        $pin = MapFeature::query()->sole();
        $this->assertSame(['type' => 'Point', 'coordinates' => [138.5, 36.5]], $pin->geometry);

        OpenPneServer::tool(SaveMapFeatureTool::class, ['map_id' => $map->id, 'kind' => 'polygon', 'points' => [['lat' => 36.5, 'lng' => 138.5], ['lat' => 36.6, 'lng' => 138.5], ['lat' => 36.6, 'lng' => 138.6]], 'name' => '駐車場'])->assertOk();
        OpenPneServer::tool(SaveMapFeatureTool::class, ['map_id' => $map->id, 'kind' => 'line', 'points' => [['lat' => 36.5, 'lng' => 138.5]]])->assertHasErrors(['do not make a line']);

        OpenPneServer::tool(SaveMapFeatureTool::class, ['map_id' => $map->id, 'place_id' => $pin->id, 'points' => [['lat' => 36.4, 'lng' => 138.4]]])->assertOk();
        $this->assertSame(['受付', [138.4, 36.4]], [$pin->refresh()->name, $pin->geometry['coordinates']]);
        OpenPneServer::tool(DeleteMapFeatureTool::class, ['map_id' => $map->id, 'place_id' => $pin->id])->assertOk();
        $this->assertSame(['駐車場'], MapFeature::query()->pluck('name')->all());
        $this->assertSame(['create', 'create', 'create', 'move', 'delete'], MapChange::query()->orderBy('id')->pluck('action')->all());
    }

    public function test_a_map_only_its_owner_may_edit_takes_no_places_from_others_but_their_notes_can_be_marked_done(): void
    {
        $owner = Member::factory()->create();
        $other = Member::factory()->create();
        $map = Map::query()->create(['owner_id' => $owner->id, 'title' => '本部', 'scope' => Map::SCOPE_MEMBERS, 'edit_scope' => Map::EDIT_OWNER,
            'center_lat' => 36.5, 'center_lng' => 138.5, 'zoom' => 18]);
        $mine = MapNote::query()->create(['map_id' => $map->id, 'member_id' => $other->id, 'lat' => 36.5, 'lng' => 138.5, 'body' => '水場はどこ？']);
        $theirs = MapNote::query()->create(['map_id' => $map->id, 'member_id' => $owner->id, 'lat' => 36.5, 'lng' => 138.5, 'body' => 'ここに机']);
        $this->actAs($other);

        OpenPneServer::tool(SaveMapFeatureTool::class, ['map_id' => $map->id, 'kind' => 'point', 'points' => [['lat' => 36.5, 'lng' => 138.5]]])->assertHasErrors(['may not add places']);
        OpenPneServer::tool(ResolveMapNoteTool::class, ['note_id' => $theirs->id])->assertHasErrors(['Only the person who put this note']);
        OpenPneServer::tool(ResolveMapNoteTool::class, ['note_id' => $mine->id])
            ->assertOk()->assertStructuredContent(fn ($json) => $json->where('note.resolvedBy.memberId', $other->id)->etc());
        OpenPneServer::tool(ResolveMapNoteTool::class, ['note_id' => $mine->id, 'resolved' => false])->assertOk();
        $this->assertNull($mine->refresh()->resolved_at);
    }

    public function test_a_stock_page_is_moved_leaving_a_redirect(): void
    {
        $this->actAs(Member::factory()->create());
        OpenPneServer::tool(SaveStockPageTool::class, ['title' => '集合場所', 'content' => '駅の北口'])->assertOk();

        OpenPneServer::tool(MoveStockPageTool::class, ['from' => '集合場所', 'to' => '集合 場所と時間', 'reason' => '時間も書く'])
            ->assertOk()->assertStructuredContent(fn ($json) => $json->where('page.title', '集合 場所と時間')->where('page.movedFrom', '集合場所')->etc());
        $this->assertSame('駅の北口', StockPage::query()->where('title', '集合 場所と時間')->sole()->content);
        $this->assertTrue(StockPage::query()->where('title', '集合場所')->exists());

        OpenPneServer::tool(MoveStockPageTool::class, ['from' => '集合 場所と時間', 'to' => '特別:検索'])->assertHasErrors(['使えません']);
        OpenPneServer::tool(MoveStockPageTool::class, ['from' => '無いページ', 'to' => 'どこか'])->assertHasErrors(['No such Stock page']);
    }

    public function test_talk_is_searched_only_in_rooms_you_can_read(): void
    {
        $mine = $this->group();
        $me = $this->memberOf($mine);
        $elsewhere = $this->group();
        $stranger = $this->memberOf($elsewhere);
        $this->say($mine, $me, 'テントは三つ持っていく');
        $this->say($elsewhere, $stranger, 'テントの話は内緒');
        $this->actAs($me);

        OpenPneServer::tool(SearchTalkTool::class, ['query' => 'テント'])
            ->assertOk()->assertStructuredContent(fn ($json) => $json->has('messages', 1)->where('messages.0.groupId', $mine->id)->where('messages.0.body', 'テントは三つ持っていく')->etc());
        OpenPneServer::tool(SearchTalkTool::class, ['query' => 'テント', 'group_id' => $elsewhere->id])->assertHasErrors(['No such talk room']);
    }
}

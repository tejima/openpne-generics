<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Maps\Map;
use App\Features\Priv8Notify\Priv8Notice;
use App\Features\Priv8Notify\Priv8NotificationRows;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** priv8: 付箋への返信・解決のお知らせ（map-note-notify）と、付箋のリンクのカード（map-note-link-card） */
class MapNoteSocialTest extends TestCase
{
    use RefreshDatabase;

    private Member $author;

    private Member $other;

    private Map $map;

    private int $note;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.maps' => true, 'priv8.map_note_social' => true]);
        $this->author = Member::factory()->create(['name' => '花子']);
        $this->other = Member::factory()->create(['name' => '太郎']);
        $this->actingAs($this->other)->post('/map/create', ['title' => '会場'])->assertRedirect();
        $this->map = Map::query()->sole();
        $this->note = $this->actingAs($this->author)->postJson("/map/{$this->map->id}/notes", ['lat' => 36.5, 'lng' => 138.5, 'body' => "水場が\nほしい"])->json('note.id');
    }

    private function reply(Member $by, string $body): void
    {
        $this->actingAs($by)->postJson("/map/{$this->map->id}/notes/{$this->note}/replies", ['body' => $body])->assertCreated();
    }

    public function test_replies_by_others_reach_the_author_as_one_notice_until_it_is_read(): void
    {
        $this->reply($this->author, '自分の返信');
        $this->assertCount(0, $this->author->notifications()->get());

        $this->reply($this->other, '賛成');
        $this->reply($this->other, '場所はここ');
        $row = $this->author->notifications()->sole();
        $this->assertSame([Priv8Notice::MAP_NOTE_REPLIED, 2, '場所はここ'], [$row->data['type'], $row->data['count'], $row->data['excerpt']]);
        $this->assertCount(0, $this->other->notifications()->get());

        app()->setLocale('ja');
        $this->assertSame('マップ「会場」のあなたの付箋に新しい返信が2件あります（最新は太郎さん）。', Priv8NotificationRows::label($row->data, '太郎'));
        $this->assertSame('太郎さんがマップ「会場」のあなたの付箋に返信しました。', Priv8NotificationRows::label(['count' => 1] + $row->data, '太郎'));
        app()->setLocale('en');

        $this->actingAs($this->author)->post("/notifications/{$row->id}/open")->assertRedirect("/map/{$this->map->id}?note={$this->note}");
        $this->reply($this->other, '読んだあと');
        $this->assertCount(2, $this->author->notifications()->get());
    }

    public function test_resolving_someone_elses_note_tells_the_author_once_and_reopening_does_not(): void
    {
        $url = "/map/{$this->map->id}/notes/{$this->note}/resolve";
        $this->actingAs($this->other)->postJson($url, ['resolved' => true])->assertOk();
        $this->actingAs($this->other)->postJson($url, ['resolved' => true])->assertOk();
        $this->actingAs($this->other)->postJson($url, ['resolved' => false])->assertOk();
        $row = $this->author->notifications()->sole();
        $this->assertSame([Priv8Notice::MAP_NOTE_RESOLVED, 1], [$row->data['type'], $row->data['count']]);

        $row->delete();
        $this->actingAs($this->author)->postJson($url, ['resolved' => true])->assertOk();
        $this->assertCount(0, $this->author->notifications()->get());
    }

    public function test_a_mention_in_the_reply_is_not_doubled_and_a_reader_who_lost_the_map_gets_nothing(): void
    {
        $this->reply($this->other, '@花子 見て');
        $this->assertSame(['priv8_kit_mentioned'], $this->author->notifications()->get()->map(fn ($n) => $n->data['kind'])->all());

        $this->author->notifications()->delete();
        $this->map->update(['scope' => Map::SCOPE_GROUP, 'group_id' => Group::factory()->create()->getKey()]);
        $this->reply($this->other, 'もう見えない');
        $this->assertCount(0, $this->author->notifications()->get());
    }

    public function test_a_note_link_becomes_a_card_only_for_those_who_can_see_the_map(): void
    {
        $this->reply($this->other, '賛成');
        $card = "/map/{$this->map->id}/card?note=";
        $this->actingAs($this->other)->getJson($card.$this->note)->assertOk()
            ->assertJsonPath('card.kind', 'note')->assertJsonPath('card.name', '水場が ほしい')
            ->assertJsonPath('card.author', '花子')->assertJsonPath('card.replies', 1)->assertJsonPath('card.resolved', false)
            ->assertJsonPath('card.window.lat', 36.5);
        $this->actingAs($this->other)->getJson($card.'999999')->assertOk()->assertJsonPath('card.missing', true);

        $this->map->update(['scope' => Map::SCOPE_GROUP, 'group_id' => Group::factory()->create()->getKey()]);
        $this->actingAs($this->author)->getJson($card.$this->note)->assertNotFound()->assertJsonMissingPath('card');
    }

    public function test_nothing_changes_while_the_setting_is_off(): void
    {
        config(['priv8.map_note_social' => false]);
        $this->reply($this->other, '賛成');
        $this->actingAs($this->other)->postJson("/map/{$this->map->id}/notes/{$this->note}/resolve", ['resolved' => true])->assertOk();
        $this->assertCount(0, $this->author->notifications()->get());
        $this->actingAs($this->other)->getJson("/map/{$this->map->id}/card?note={$this->note}")->assertOk()->assertJsonPath('card.kind', 'map');
    }
}

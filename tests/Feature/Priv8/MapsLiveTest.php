<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Maps\Map;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: 開いているマップにほかの人の変更を取り込む（polish-map-live、/map/{id}/live）。 */
class MapsLiveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['priv8.maps' => true]);
    }

    private function makeMap(Member $owner): Map
    {
        $this->actingAs($owner)->post('/map/create', ['title' => '会場全体'])->assertRedirect();
        $map = Map::query()->latest('id')->firstOrFail();
        $map->update(['edit_scope' => Map::EDIT_VIEWERS]);

        return $map->refresh();
    }

    public function test_the_stamp_stays_until_someone_changes_the_map_and_then_the_change_comes_with_who_did_it(): void
    {
        $me = Member::factory()->create();
        $other = Member::factory()->create(['name' => '花子']);
        $map = $this->makeMap($me);

        $live = null;
        $this->actingAs($me)->get("/map/{$map->id}")->assertInertia(function (AssertableInertia $page) use (&$live) {
            $live = $page->toArray()['props']['live'];
        });
        $this->actingAs($me)->getJson("/map/{$map->id}/live?stamp={$live['stamp']}")->assertOk()->assertExactJson(['stamp' => $live['stamp'], 'changed' => false]);

        $this->actingAs($other)->postJson("/map/{$map->id}/features", ['kind' => 'point', 'name' => '発電機A', 'geometry' => ['type' => 'Point', 'coordinates' => [138.5, 36.5]]])->assertCreated();

        $res = $this->actingAs($me)->getJson("/map/{$map->id}/live?stamp={$live['stamp']}&after={$live['lastChangeId']}")->assertOk();
        $res->assertJsonPath('changed', true)
            ->assertJsonPath('features.0.name', '発電機A')
            ->assertJsonPath('recent.0.who', '花子')
            ->assertJsonPath('recent.0.action', 'create');
        $this->assertNotSame($live['stamp'], $res->json('stamp'));

        // 自分の変更は知らせない（中身は返る）
        $this->actingAs($me)->postJson("/map/{$map->id}/features", ['kind' => 'point', 'name' => '受付', 'geometry' => ['type' => 'Point', 'coordinates' => [138.51, 36.51]]])->assertCreated();
        $this->actingAs($me)->getJson("/map/{$map->id}/live?stamp={$res->json('stamp')}&after={$res->json('lastChangeId')}")
            ->assertJsonPath('changed', true)
            ->assertJsonPath('recent', [])
            ->assertJsonCount(2, 'features');
    }

    public function test_sticky_notes_and_replies_change_the_stamp_too(): void
    {
        $me = Member::factory()->create();
        $map = $this->makeMap($me);
        $first = $this->actingAs($me)->getJson("/map/{$map->id}/live")->json('stamp');

        $note = $this->actingAs($me)->postJson("/map/{$map->id}/notes", ['lat' => 36.5, 'lng' => 138.5, 'body' => 'ここ'])->assertCreated()->json('note.id');
        $second = $this->actingAs($me)->getJson("/map/{$map->id}/live?stamp={$first}")->assertJsonPath('changed', true)->assertJsonPath('notes.0.body', 'ここ')->json('stamp');

        $this->actingAs($me)->postJson("/map/{$map->id}/notes/{$note}/replies", ['body' => '了解'])->assertCreated();
        $this->actingAs($me)->getJson("/map/{$map->id}/live?stamp={$second}")->assertJsonPath('changed', true);
    }

    public function test_a_member_who_cannot_see_the_map_gets_nothing(): void
    {
        $me = Member::factory()->create();
        $map = $this->makeMap($me);
        $map->update(['scope' => Map::SCOPE_GROUP, 'group_id' => Group::factory()->create()->getKey()]);

        $this->actingAs(Member::factory()->create())->getJson("/map/{$map->id}/live")->assertNotFound();
    }
}

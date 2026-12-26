<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8Maps\Map;
use App\Features\Priv8Maps\MapChange;
use App\Features\Priv8Maps\MapDiaryLinks;
use App\Features\Priv8Maps\MapFeature;
use App\Features\Priv8Maps\MapGroupPin;
use App\Features\Priv8Maps\MapImages;
use App\Features\Priv8Maps\MapMemberPin;
use App\Models\Diary;
use App\Models\DiaryImage;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: マップ（App\Features\Priv8Maps、/map）。 */
class MapsTest extends TestCase
{
    use RefreshDatabase;

    private const JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['priv8.maps' => true]);
    }

    private function makeMap(Member $owner, array $over = []): Map
    {
        $this->actingAs($owner)->post('/map/create', ['title' => '会場全体'])->assertRedirect();

        $map = Map::query()->latest('id')->firstOrFail();
        $map->update($over);

        return $map->refresh();
    }

    private function join(Member $member, Group $group): void
    {
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
    }

    /** @return array<string, mixed> */
    private function point(float $lng = 139.767125, float $lat = 35.681236): array
    {
        return ['kind' => 'point', 'geometry' => ['type' => 'Point', 'coordinates' => [$lng, $lat]]];
    }

    private function addFeature(Member $member, Map $map, array $data = []): int
    {
        return (int) $this->actingAs($member)
            ->postJson("/map/{$map->id}/features", $data + $this->point())
            ->assertCreated()
            ->json('feature.id');
    }

    public function test_a_guest_is_sent_to_the_login_and_the_switch_off_answers_404(): void
    {
        $this->get('/map')->assertRedirect();
        config(['priv8.maps' => false]);
        $this->actingAs(Member::factory()->create())->get('/map')->assertNotFound();
    }

    public function test_a_new_map_opens_on_tsumagoi_with_the_default_layers_and_the_osm_tiles(): void
    {
        $owner = Member::factory()->create();
        $map = $this->makeMap($owner);

        $this->assertSame('会場全体', $map->title);
        $this->assertEqualsWithDelta(35.681236, $map->center_lat, 1e-7);
        $this->assertEqualsWithDelta(139.767125, $map->center_lng, 1e-7);
        $this->assertSame(18, $map->zoom);
        $this->assertSame(['施設', '設備', 'インフラ', 'アート', '区画', '安全・危険情報', '運営拠点'], $map->layers()->pluck('name')->all());

        $this->actingAs($owner)->get("/map/{$map->id}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('maps/show')
                ->where('map.effectiveTileUrl', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png')
                ->where('canEdit', true)
                ->where('canManage', true)
                ->has('layers', 7)
                ->etc());

        // 一覧にも出る
        $this->actingAs(Member::factory()->create())->get('/map')
            ->assertInertia(fn (AssertableInertia $page) => $page->component('maps/index')->has('maps', 1)->etc());
    }

    public function test_a_group_map_is_hidden_from_people_outside_the_group(): void
    {
        $group = Group::factory()->create();
        $owner = Member::factory()->create();
        $member = Member::factory()->create();
        $this->join($owner, $group);
        $this->join($member, $group);
        $outsider = Member::factory()->create();

        $this->actingAs($owner)->post('/map/create', ['title' => '電源', 'groupId' => $group->id])->assertRedirect();
        $map = Map::query()->sole();
        $this->assertSame(Map::SCOPE_GROUP, $map->scope);

        $this->actingAs($member)->get("/map/{$map->id}")->assertOk();
        $this->actingAs($outsider)->get("/map/{$map->id}")->assertNotFound();
        $this->actingAs($outsider)->postJson("/map/{$map->id}/features", $this->point())->assertNotFound();
        $this->actingAs($outsider)->getJson("/map/{$map->id}/history")->assertNotFound();
        $this->actingAs($outsider)->get('/map')->assertInertia(fn (AssertableInertia $page) => $page->has('maps', 0)->etc());
    }

    public function test_pins_lines_and_polygons_are_kept_as_geojson_and_bad_shapes_are_refused(): void
    {
        $owner = Member::factory()->create();
        $map = $this->makeMap($owner);

        $this->addFeature($owner, $map, $this->point(139.76712512345678, 36.5872));
        $this->addFeature($owner, $map, ['kind' => 'line', 'geometry' => ['type' => 'LineString', 'coordinates' => [[138.5, 36.5], [138.5, 36.5], [138.51, 36.51]]]]);
        $this->addFeature($owner, $map, ['kind' => 'polygon', 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[138.5, 36.5], [138.51, 36.5], [138.51, 36.51]]]]]);

        $rows = MapFeature::query()->orderBy('id')->get();
        $this->assertSame(['type' => 'Point', 'coordinates' => [139.7671251, 36.5872]], $rows[0]->geometry);
        // 続けて同じ点は一つに
        $this->assertSame([[138.5, 36.5], [138.51, 36.51]], $rows[1]->geometry['coordinates']);
        // 面の輪は閉じる
        $this->assertSame([[[138.5, 36.5], [138.51, 36.5], [138.51, 36.51], [138.5, 36.5]]], $rows[2]->geometry['coordinates']);
        $this->assertSame($owner->id, $rows[0]->created_by);

        $bad = [
            ['kind' => 'point', 'geometry' => ['type' => 'Point', 'coordinates' => [200, 36]]],
            ['kind' => 'line', 'geometry' => ['type' => 'LineString', 'coordinates' => [[138.5, 36.5]]]],
            ['kind' => 'polygon', 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[1, 1], [2, 2], [1, 1]]]]],
            ['kind' => 'line', 'geometry' => ['type' => 'Point', 'coordinates' => [1, 1]]],
        ];
        foreach ($bad as $data) {
            $this->actingAs($owner)->postJson("/map/{$map->id}/features", $data)->assertUnprocessable()->assertJsonValidationErrors('geometry');
        }
    }

    public function test_the_edit_scope_decides_who_may_place_and_the_responsible_group_may_edit_its_own(): void
    {
        $team = Group::factory()->create(['name' => '電源チーム']);
        $owner = Member::factory()->create();
        $crew = Member::factory()->create();
        $viewer = Member::factory()->create();
        $this->join($crew, $team);
        $map = $this->makeMap($owner, ['edit_scope' => Map::EDIT_OWNER]);

        // 作った人だけ: ほかの人は置けない
        $this->actingAs($viewer)->postJson("/map/{$map->id}/features", $this->point())->assertNotFound();
        $this->actingAs($viewer)->get("/map/{$map->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('canEdit', false)->etc());

        $generator = $this->addFeature($owner, $map, ['name' => '発電機A', 'groupId' => $team->id]);
        $toilet = $this->addFeature($owner, $map, ['name' => 'トイレ']);

        // 管理担当グループのメンバーは、そのオブジェクトだけ直せる
        $this->actingAs($crew)->postJson("/map/{$map->id}/features/{$generator}", ['description' => '5kVA'])->assertOk();
        $this->actingAs($crew)->postJson("/map/{$map->id}/features/{$toilet}", ['description' => 'x'])->assertForbidden();
        $this->actingAs($viewer)->postJson("/map/{$map->id}/features/{$generator}", ['description' => 'x'])->assertForbidden();
        $this->actingAs($viewer)->postJson("/map/{$map->id}/features/{$generator}/delete")->assertForbidden();

        // グループのメンバー: 編集のグループの人は置ける
        $map->update(['edit_scope' => Map::EDIT_GROUP, 'edit_group_id' => $team->id]);
        $this->addFeature($crew, $map);
        $this->actingAs($viewer)->postJson("/map/{$map->id}/features", $this->point())->assertNotFound();

        // 見られる人全員
        $map->update(['edit_scope' => Map::EDIT_VIEWERS, 'edit_group_id' => null]);
        $this->addFeature($viewer, $map);
    }

    public function test_changes_are_recorded_with_who_and_what_and_a_move_is_told_apart(): void
    {
        $owner = Member::factory()->create();
        $editor = Member::factory()->create();
        $map = $this->makeMap($owner);
        $id = $this->addFeature($owner, $map, ['name' => '受付']);

        $this->actingAs($editor)->postJson("/map/{$map->id}/features/{$id}", ['name' => '総合受付', 'category' => '施設'])->assertOk()
            ->assertJsonPath('feature.updatedBy.id', $editor->id);
        $this->actingAs($editor)->postJson("/map/{$map->id}/features/{$id}", $this->point(138.509, 36.588))->assertOk();
        // 何も変わらなければ残さない
        $this->actingAs($editor)->postJson("/map/{$map->id}/features/{$id}", ['name' => '総合受付'])->assertOk();
        $this->actingAs($editor)->postJson("/map/{$map->id}/features/{$id}/delete")->assertOk();
        $this->assertNull(MapFeature::query()->find($id));

        $changes = MapChange::query()->where('target_kind', 'feature')->orderBy('id')->get();
        $this->assertSame(['create', 'update', 'move', 'delete'], $changes->pluck('action')->all());
        $this->assertSame(['name' => '受付', 'category' => null], $changes[1]->changes['before']);
        $this->assertSame(['name' => '総合受付', 'category' => '施設'], $changes[1]->changes['after']);
        $this->assertSame([138.509, 36.588], $changes[2]->changes['after']['geometry']['coordinates']);
        $this->assertSame($editor->id, $changes[3]->member_id);

        $this->actingAs($owner)->getJson("/map/{$map->id}/history?feature={$id}")
            ->assertOk()
            ->assertJsonCount(4, 'changes')
            ->assertJsonPath('changes.0.action', 'delete')
            ->assertJsonPath('changes.1.fields', ['geometry']);
    }

    public function test_photos_are_kept_with_the_upstream_files_and_shown_only_on_the_map(): void
    {
        $group = Group::factory()->create();
        $owner = Member::factory()->create();
        $this->join($owner, $group);
        $map = $this->makeMap($owner, ['scope' => Map::SCOPE_GROUP, 'group_id' => $group->id]);
        $id = $this->addFeature($owner, $map);

        $url = $this->actingAs($owner)
            ->post("/map/{$map->id}/features/{$id}/images", ['image' => UploadedFile::fake()->image('発電機.png', 40, 30)], self::JSON)
            ->assertCreated()
            ->json('feature.photos.0.url');

        $this->actingAs($owner)->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs(Member::factory()->create())->get($url)->assertNotFound();
        $file = File::query()->where('related_entity_type', MapImages::RELATED_TYPE)->sole();
        $this->actingAs($owner)->get($file->url())->assertNotFound();

        $this->actingAs($owner)->postJson("/map/{$map->id}/features/{$id}/images/{$file->name}/delete")->assertOk()->assertJsonCount(0, 'feature.photos');
        $this->assertSame(0, File::query()->where('related_entity_type', MapImages::RELATED_TYPE)->count());

        // マップを消すと、写真も消える
        $this->actingAs($owner)->post("/map/{$map->id}/features/{$id}/images", ['image' => UploadedFile::fake()->image('b.png', 10, 10)], self::JSON)->assertCreated();
        $this->actingAs($owner)->post("/map/{$map->id}/delete")->assertRedirect('/map');
        $this->assertSame(0, Map::query()->count());
        $this->assertSame(0, MapFeature::query()->count());
        $this->assertSame(0, File::query()->where('related_entity_type', MapImages::RELATED_TYPE)->count());
    }

    public function test_only_the_owner_and_administrators_manage_layers_and_settings(): void
    {
        $owner = Member::factory()->create();
        $member = Member::factory()->create();
        $map = $this->makeMap($owner);
        $layer = $map->layers()->firstOrFail();
        $id = $this->addFeature($owner, $map, ['layerId' => $layer->id]);

        $this->actingAs($member)->postJson("/map/{$map->id}/layers", ['name' => '水道', 'color' => '#0000ff'])->assertNotFound();
        $this->actingAs($member)->postJson("/map/{$map->id}/settings", ['title' => 'x'])->assertNotFound();
        $this->actingAs($member)->post("/map/{$map->id}/delete")->assertNotFound();

        $new = $this->actingAs($owner)->postJson("/map/{$map->id}/layers", ['name' => '水道', 'color' => '#0000FF', 'icon' => '💧', 'visible' => false])
            ->assertCreated()->assertJsonPath('layer.color', '#0000ff')->assertJsonPath('layer.visible', false)->json('layer.id');
        $this->actingAs($owner)->postJson("/map/{$map->id}/layers/order", ['ids' => [$new, $layer->id]])->assertOk()->assertJsonPath('layers.0.id', $new);
        $this->actingAs($owner)->postJson("/map/{$map->id}/layers/{$layer->id}", ['name' => '施設（常設）', 'color' => '#123456'])->assertOk();

        // レイヤーを消しても、中のオブジェクトは残る
        $this->actingAs($owner)->postJson("/map/{$map->id}/layers/{$layer->id}/delete")->assertOk();
        $this->assertNull(MapFeature::query()->findOrFail($id)->layer_id);

        // ほかのマップのレイヤーは選べない
        $otherLayer = $this->makeMap($owner)->layers()->firstOrFail();
        $this->actingAs($owner)->postJson("/map/{$map->id}/features/{$id}", ['layerId' => $otherLayer->id])->assertUnprocessable();

        // サイトの管理者も管理できる
        $admin = Member::factory()->administrator()->create();
        $this->actingAs($admin)->postJson("/map/{$map->id}/layers", ['name' => '駐車場', 'color' => '#999999'])->assertCreated();
    }

    public function test_settings_change_the_start_view_and_the_tiles_but_only_to_an_https_template(): void
    {
        $owner = Member::factory()->create();
        $map = $this->makeMap($owner);
        $base = [
            'title' => '夏まつりの会場全体',
            'scope' => 'members',
            'editScope' => 'viewers',
            'centerLat' => 36.5881,
            'centerLng' => 138.5101,
            'zoom' => 17,
        ];

        $this->actingAs($owner)->postJson("/map/{$map->id}/settings", $base + ['tileUrl' => 'http://example.com/{z}/{x}/{y}.png'])->assertUnprocessable()->assertJsonValidationErrors('tileUrl');
        $this->actingAs($owner)->postJson("/map/{$map->id}/settings", $base + ['tileUrl' => 'https://example.com/tiles.png'])->assertUnprocessable()->assertJsonValidationErrors('tileUrl');
        $this->actingAs($owner)->postJson("/map/{$map->id}/settings", ['scope' => 'group'] + $base)->assertUnprocessable()->assertJsonValidationErrors('groupId');

        $this->actingAs($owner)->postJson("/map/{$map->id}/settings", $base + ['tileUrl' => 'https://tiles.example.com/{z}/{x}/{y}.png', 'tileAttribution' => '© Example'])
            ->assertOk()
            ->assertJsonPath('map.zoom', 17)
            ->assertJsonPath('map.effectiveTileUrl', 'https://tiles.example.com/{z}/{x}/{y}.png');
        $map->refresh();
        $this->assertSame('夏まつりの会場全体', $map->title);
        $this->assertEqualsWithDelta(36.5881, $map->center_lat, 1e-7);

        $change = MapChange::query()->where('target_kind', 'map')->where('action', 'update')->sole();
        $this->assertSame(17, $change->changes['after']['zoom']);
    }

    public function test_every_group_is_on_every_map_and_its_members_or_editors_place_it(): void
    {
        $camp = Group::factory()->create(['name' => 'センターキャンプ']);
        $other = Group::factory()->create(['name' => '電源チーム']);
        $owner = Member::factory()->create();
        $camper = Member::factory()->create();
        $stranger = Member::factory()->create();
        $this->join($camper, $camp);
        $map = $this->makeMap($owner, ['edit_scope' => Map::EDIT_OWNER]);

        // 置く前は、どのグループも「未配置」（position が null）
        $this->actingAs($camper)->get("/map/{$map->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('groupPins', 2)
                ->where('groupPins.0.name', 'センターキャンプ')
                ->where('groupPins.0.position', null)
                ->where('groupPins.0.canMove', true)
                ->where('groupPins.1.canMove', false)
                ->etc());

        // グループのメンバーは自分のグループを置ける。ほかのグループは置けない
        $this->actingAs($camper)->postJson("/map/{$map->id}/pins/group/{$camp->id}", ['lat' => 36.5871234567, 'lng' => 138.5088])
            ->assertOk()->assertJsonPath('position.lat', 36.5871235);
        $this->actingAs($camper)->postJson("/map/{$map->id}/pins/group/{$other->id}", ['lat' => 36.5, 'lng' => 138.5])->assertForbidden();
        $this->actingAs($stranger)->postJson("/map/{$map->id}/pins/group/{$camp->id}", ['lat' => 36.5, 'lng' => 138.5])->assertForbidden();
        // マップを編集できる人は、どのグループも置ける
        $this->actingAs($owner)->postJson("/map/{$map->id}/pins/group/{$other->id}", ['lat' => 36.59, 'lng' => 138.51])->assertOk();

        // 位置はマップごと
        $next = $this->makeMap($owner);
        $this->actingAs($owner)->get("/map/{$next->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('groupPins.0.position', null)->etc());

        // 動かす・未配置に戻す
        $this->actingAs($camper)->postJson("/map/{$map->id}/pins/group/{$camp->id}", ['lat' => 36.588, 'lng' => 138.509])->assertOk();
        $this->actingAs($camper)->postJson("/map/{$map->id}/pins/group/{$camp->id}", ['lat' => null, 'lng' => null])->assertOk()->assertJsonPath('position', null);
        $this->assertDatabaseMissing('priv8_map_group_pins', ['map_id' => $map->id, 'group_id' => $camp->id]);

        $this->actingAs($owner)->getJson("/map/{$map->id}/history?group={$camp->id}")
            ->assertOk()
            ->assertJsonPath('changes.0.action', 'unplace')
            ->assertJsonPath('changes.1.action', 'move')
            ->assertJsonPath('changes.2.action', 'place')
            ->assertJsonPath('changes.2.targetName', 'センターキャンプ');

        // 新しいグループは、自動で「未配置」に出る
        Group::factory()->create(['name' => 'アートキャンプ']);
        $this->actingAs($owner)->get("/map/{$map->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->has('groupPins', 3)->where('groupPins.0.name', 'アートキャンプ')->where('groupPins.0.position', null)->etc());
    }

    public function test_group_pins_follow_the_map_view_rule_and_the_group_switch(): void
    {
        $group = Group::factory()->create();
        $owner = Member::factory()->create();
        $this->join($owner, $group);
        $outsider = Member::factory()->create();
        $map = $this->makeMap($owner, ['scope' => Map::SCOPE_GROUP, 'group_id' => $group->id]);

        $this->actingAs($outsider)->postJson("/map/{$map->id}/pins/group/{$group->id}", ['lat' => 36.5, 'lng' => 138.5])->assertNotFound();
        $this->actingAs($owner)->postJson("/map/{$map->id}/pins/group/999999", ['lat' => 36.5, 'lng' => 138.5])->assertNotFound();
        $this->actingAs($owner)->postJson("/map/{$map->id}/pins/group/{$group->id}", ['lat' => 100, 'lng' => 138.5])->assertUnprocessable();
    }

    public function test_a_map_can_use_one_big_image_as_its_background_and_switch_back(): void
    {
        $group = Group::factory()->create();
        $owner = Member::factory()->create();
        $editor = Member::factory()->create();
        $outsider = Member::factory()->create();
        $this->join($owner, $group);
        $this->join($editor, $group);

        // 作るときに画像を選ぶと、設定を開いて画像を求める
        $this->actingAs($owner)->post('/map/create', ['title' => '組織図', 'groupId' => $group->id, 'background' => 'image'])
            ->assertRedirect();
        $map = Map::query()->where('title', '組織図')->firstOrFail();
        $this->assertSame(Map::BACKGROUND_OSM, $map->background);
        $this->actingAs($owner)->get("/map/{$map->id}?setup=image")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('setup', true)->where('map.image', null)->etc());
        $map->update(['scope' => Map::SCOPE_GROUP, 'group_id' => $group->id]);

        $base = ['title' => '組織図', 'scope' => 'group', 'groupId' => $group->id, 'editScope' => 'viewers', 'centerLat' => 36.5, 'centerLng' => 138.5, 'zoom' => 18];
        // 画像なしでは画像のモードにできない
        $this->actingAs($owner)->postJson("/map/{$map->id}/settings", $base + ['background' => 'image'])
            ->assertUnprocessable()->assertJsonValidationErrors('background');

        // 画像を置けるのは管理する人だけ。置くと画像のモードになる
        $this->actingAs($editor)->post("/map/{$map->id}/background", ['image' => UploadedFile::fake()->image('org.png', 400, 300)], self::JSON)->assertNotFound();
        $first = $this->actingAs($owner)->post("/map/{$map->id}/background", ['image' => UploadedFile::fake()->image('org.png', 400, 300)], self::JSON)
            ->assertCreated()
            ->assertJsonPath('map.background', 'image')
            ->assertJsonPath('map.image.width', 400)
            ->assertJsonPath('map.image.height', 300)
            ->json('map.image.url');

        // 画像はマップを見られる人にだけ出す
        $this->actingAs($editor)->get($first)->assertOk();
        $this->actingAs($outsider)->get($first)->assertNotFound();

        // 画像の上でも、ピンとグループのピンは置ける（長い辺が 100 の座標）
        $this->actingAs($editor)->postJson("/map/{$map->id}/features", ['kind' => 'point', 'geometry' => ['type' => 'Point', 'coordinates' => [50, -37.5]]])->assertCreated();
        $this->actingAs($editor)->postJson("/map/{$map->id}/pins/group/{$group->id}", ['lat' => -10, 'lng' => 20])->assertOk();

        // 置き換えると前の画像は消え、URL も変わる
        $second = $this->actingAs($owner)->post("/map/{$map->id}/background", ['image' => UploadedFile::fake()->image('org2.png', 200, 500)], self::JSON)
            ->assertCreated()->json('map.image.url');
        $this->assertNotSame($first, $second);
        $this->actingAs($owner)->get($first)->assertNotFound();
        $this->assertSame(1, File::query()->where('related_entity_type', MapImages::BACKGROUND_TYPE)->where('related_entity_id', $map->id)->count());

        // 地図に戻せる（画像は残るので、また切り替えられる）
        $this->actingAs($owner)->postJson("/map/{$map->id}/settings", $base + ['background' => 'osm'])
            ->assertOk()->assertJsonPath('map.background', 'osm');
        $this->actingAs($owner)->postJson("/map/{$map->id}/settings", $base + ['background' => 'image'])
            ->assertOk()->assertJsonPath('map.background', 'image');

        // マップを消すと背景の画像も消える
        $this->actingAs($owner)->post("/map/{$map->id}/delete")->assertRedirect();
        $this->assertSame(0, File::query()->where('related_entity_type', MapImages::BACKGROUND_TYPE)->where('related_entity_id', $map->id)->count());
    }

    public function test_unplaced_groups_can_be_laid_out_on_the_map_all_at_once(): void
    {
        $mine = Group::factory()->create(['name' => 'センターキャンプ']);
        $other = Group::factory()->create(['name' => '電源チーム']);
        $placed = Group::factory()->create(['name' => 'アート']);
        $owner = Member::factory()->create();
        $camper = Member::factory()->create();
        $this->join($camper, $mine);
        $map = $this->makeMap($owner, ['edit_scope' => Map::EDIT_OWNER]);
        $this->actingAs($owner)->postJson("/map/{$map->id}/pins/group/{$placed->id}", ['lat' => 36.1, 'lng' => 138.1])->assertOk();

        $pins = [
            ['id' => $mine->id, 'lat' => 36.5, 'lng' => 138.5],
            ['id' => $other->id, 'lat' => 36.6, 'lng' => 138.6],
            ['id' => $placed->id, 'lat' => 36.7, 'lng' => 138.7],
            ['id' => 999999, 'lat' => 36.8, 'lng' => 138.8],
        ];

        // マップを編集できない人は、自分のグループだけ並ぶ
        $this->actingAs($camper)->postJson("/map/{$map->id}/pins/group/arrange", ['pins' => $pins])
            ->assertOk()
            ->assertJsonCount(1, 'placed')
            ->assertJsonPath('placed.0.id', $mine->id);

        // 編集できる人は残りを並べる。置いてあるグループ（アート）は動かさない
        $this->actingAs($owner)->postJson("/map/{$map->id}/pins/group/arrange", ['pins' => $pins])
            ->assertOk()
            ->assertJsonCount(1, 'placed')
            ->assertJsonPath('placed.0.id', $other->id);
        $this->assertDatabaseHas('priv8_map_group_pins', ['map_id' => $map->id, 'group_id' => $placed->id, 'lat' => 36.1]);

        $this->actingAs($owner)->getJson("/map/{$map->id}/history?group={$other->id}")
            ->assertJsonPath('changes.0.action', 'place');
        $this->actingAs($owner)->postJson("/map/{$map->id}/pins/group/arrange", ['pins' => [['id' => $mine->id, 'lat' => 200, 'lng' => 1]]])->assertUnprocessable();
    }

    public function test_every_member_is_on_every_map_and_places_themselves_or_is_placed_by_editors(): void
    {
        $owner = Member::factory()->create(['name' => 'あおき']);
        $me = Member::factory()->create(['name' => 'いのうえ']);
        $other = Member::factory()->create(['name' => 'うえだ']);
        Member::factory()->create(['name' => 'えもと', 'is_login_rejected' => true]);
        $map = $this->makeMap($owner, ['edit_scope' => Map::EDIT_OWNER]);

        // ログインを止められた人を除く、すべてのメンバーが「未配置」で出る。動かせるのは本人だけ
        $this->actingAs($me)->get("/map/{$map->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('memberPins', 3)
                ->where('memberPins.1.name', 'いのうえ')
                ->where('memberPins.1.kind', 'member')
                ->where('memberPins.1.position', null)
                ->where('memberPins.1.canMove', true)
                ->where('memberPins.2.canMove', false)
                ->etc());

        $this->actingAs($me)->postJson("/map/{$map->id}/pins/member/{$me->id}", ['lat' => 36.58, 'lng' => 138.5])->assertOk();
        $this->actingAs($me)->postJson("/map/{$map->id}/pins/member/{$other->id}", ['lat' => 36.58, 'lng' => 138.5])->assertForbidden();
        $this->actingAs($owner)->postJson("/map/{$map->id}/pins/member/999999", ['lat' => 36.58, 'lng' => 138.5])->assertNotFound();

        // マップを編集できる人は、まとめて並べられる（置いてある人は動かさない）
        $this->actingAs($owner)->postJson("/map/{$map->id}/pins/member/arrange", ['pins' => [
            ['id' => $me->id, 'lat' => 1, 'lng' => 1],
            ['id' => $other->id, 'lat' => 36.59, 'lng' => 138.51],
            ['id' => $owner->id, 'lat' => 36.6, 'lng' => 138.52],
        ]])->assertOk()->assertJsonCount(2, 'placed');
        $this->assertDatabaseHas('priv8_map_member_pins', ['map_id' => $map->id, 'member_id' => $me->id, 'lat' => 36.58]);

        // 本人は未配置に戻せる。履歴に残る
        $this->actingAs($me)->postJson("/map/{$map->id}/pins/member/{$me->id}", ['lat' => null, 'lng' => null])->assertOk()->assertJsonPath('position', null);
        $this->actingAs($owner)->getJson("/map/{$map->id}/history?member={$me->id}")
            ->assertJsonPath('changes.0.action', 'unplace')
            ->assertJsonPath('changes.0.targetType', 'member')
            ->assertJsonPath('changes.1.action', 'place')
            ->assertJsonPath('changes.1.targetName', 'いのうえ');
    }

    public function test_the_pin_size_is_chosen_per_map_and_follows_the_background_until_chosen(): void
    {
        $owner = Member::factory()->create();
        $map = $this->makeMap($owner);
        $base = ['title' => '会場', 'scope' => 'members', 'editScope' => 'viewers', 'centerLat' => 36.5, 'centerLng' => 138.5, 'zoom' => 18];

        // 選ぶまでは、地図は画面で固定、画像は地図に合わせる
        $this->actingAs($owner)->get("/map/{$map->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('map.pinMode', 'screen')->where('map.pinSize', 'medium')->where('map.pinZoom', null)->etc());
        $this->actingAs($owner)->post("/map/{$map->id}/background", ['image' => UploadedFile::fake()->image('org.png', 400, 300)], self::JSON)
            ->assertCreated()->assertJsonPath('map.pinMode', 'map');

        $this->actingAs($owner)->postJson("/map/{$map->id}/settings", $base + ['pinMode' => 'huge'])->assertUnprocessable()->assertJsonValidationErrors('pinMode');
        $this->actingAs($owner)->postJson("/map/{$map->id}/settings", $base + ['pinSize' => 'tiny'])->assertUnprocessable()->assertJsonValidationErrors('pinSize');

        $this->actingAs($owner)->postJson("/map/{$map->id}/settings", $base + ['pinMode' => 'map', 'pinSize' => 'large', 'pinZoom' => 1.257])
            ->assertOk()
            ->assertJsonPath('map.pinMode', 'map')
            ->assertJsonPath('map.pinSize', 'large')
            ->assertJsonPath('map.pinZoom', 1.26);
        // 選んだ決め方は、背景を地図に戻しても残る
        $this->actingAs($owner)->postJson("/map/{$map->id}/settings", $base + ['background' => 'osm'])
            ->assertOk()->assertJsonPath('map.pinMode', 'map')->assertJsonPath('map.pinZoom', 1.26);
        $this->actingAs($owner)->postJson("/map/{$map->id}/settings", $base + ['pinMode' => 'screen', 'pinZoom' => null, 'pinSize' => 'xxxsmall'])
            ->assertOk()->assertJsonPath('map.pinMode', 'screen')->assertJsonPath('map.pinZoom', null)->assertJsonPath('map.pinSize', 'xxxsmall');
    }

    public function test_a_map_tag_in_a_body_opens_the_place_it_names(): void
    {
        $camp = Group::factory()->create(['name' => 'センター キャンプ']);
        $owner = Member::factory()->create(['name' => '大家']);
        $outsider = Member::factory()->create();
        $this->join($owner, $camp);
        $old = $this->makeMap($owner);
        $map = $this->makeMap($owner);
        $map->touch();
        $secret = $this->makeMap($owner, ['scope' => Map::SCOPE_GROUP, 'group_id' => $camp->id]);
        $generator = $this->addFeature($owner, $old, ['name' => '発電機A']);
        $this->addFeature($owner, $secret, ['name' => '秘密の倉庫']);
        $this->actingAs($owner)->postJson("/map/{$map->id}/pins/group/{$camp->id}", ['lat' => 36.58, 'lng' => 138.5])->assertOk();

        // オブジェクトは名前で、全角半角・大文字小文字を無視して
        $this->actingAs($outsider)->get('/map/go?name='.urlencode('発電機ａ'))->assertRedirect("/map/{$old->id}?f={$generator}");
        // グループは置かれているマップで。名前の空白は書けないので、無視して比べる
        $this->actingAs($outsider)->get('/map/go?name='.urlencode('センターキャンプ'))->assertRedirect("/map/{$map->id}?pin=group%3A{$camp->id}");
        // メンバーは置かれていなければ一番新しいマップで（そこで置ける）
        $this->actingAs($outsider)->get('/map/go?name='.urlencode('大家'))->assertRedirect("/map/{$map->id}?pin=member%3A{$owner->id}");
        // 同じ名前が無ければ、名前を含むもの
        $this->actingAs($outsider)->get('/map/go?name='.urlencode('発電'))->assertRedirect("/map/{$old->id}?f={$generator}");

        // 見られないマップのものは見つからない
        $this->actingAs($outsider)->get('/map/go?name='.urlencode('秘密の倉庫'))->assertRedirect('/map?notFound='.urlencode('秘密の倉庫'));
        $this->actingAs($outsider)->get('/map?notFound='.urlencode('秘密の倉庫'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('notFound', '秘密の倉庫')->etc());
        $this->actingAs($owner)->get('/map/go?name='.urlencode('秘密の倉庫'))->assertRedirect();
        $this->app['auth']->forgetGuards();
        $this->get('/map/go?name=x')->assertRedirect('/login');
    }

    public function test_an_org_chart_sample_draws_the_groups_and_places_everyone_on_it(): void
    {
        $owner = Member::factory()->create(['name' => '代表']);
        $a = Group::factory()->create(['name' => '運営']);
        $b = Group::factory()->create(['name' => '電源']);
        $both = Member::factory()->create(['name' => '両方']);
        $loose = Member::factory()->create(['name' => '未所属の人']);
        $this->join($both, $b);
        $this->join($both, $a);
        $this->join($owner, $b);

        $this->actingAs($owner)->post('/map/samples/org-chart')->assertRedirect();
        $map = Map::query()->where('title', '組織図（サンプル）')->firstOrFail();

        $this->assertSame(Map::BACKGROUND_IMAGE, $map->background);
        $this->assertSame(Map::PIN_MAP, $map->pin_mode);
        $this->assertNotNull(MapImages::background($map));
        // グループは 2 つとも、メンバーは 3 人とも置かれている
        $this->assertSame(2, $map->hasMany(MapGroupPin::class)->count());
        $this->assertSame(3, $map->hasMany(MapMemberPin::class)->count());

        // 二つのグループに入っている人は、一つ目のグループ（運営）の箱の中に。運営の箱は電源の箱より左
        $pin = fn (string $model, string $col, int $id) => $model::query()->where('map_id', $map->id)->where($col, $id)->firstOrFail();
        $groupA = $pin(MapGroupPin::class, 'group_id', $a->id);
        $groupB = $pin(MapGroupPin::class, 'group_id', $b->id);
        $bothPin = $pin(MapMemberPin::class, 'member_id', $both->id);
        $this->assertLessThan($groupB->lng, $groupA->lng);
        $this->assertLessThan(abs($groupB->lng - $bothPin->lng), abs($groupA->lng - $bothPin->lng));
        // 座標は画像の上（長い辺が 100、左上が原点で下がマイナス）
        foreach ([$groupA, $groupB, $bothPin] as $p) {
            $this->assertGreaterThan(0, $p->lng);
            $this->assertLessThanOrEqual(100, $p->lng);
            $this->assertLessThan(0, $p->lat);
        }
        $this->actingAs($owner)->getJson("/map/{$map->id}/history?group={$a->id}")->assertJsonPath('changes.0.action', 'place');
    }

    public function test_group_and_member_pages_show_where_they_are_on_the_maps(): void
    {
        config(['openpne.surface_mode' => 'modern_default', 'priv8.basic_pages' => true]);
        $camp = Group::factory()->create(['name' => 'センターキャンプ']);
        $owner = Member::factory()->create();
        $me = Member::factory()->create();
        $other = Member::factory()->create();
        $this->join($owner, $camp);
        $this->join($me, $camp);
        $map = $this->makeMap($owner, ['title' => '2027map', 'edit_scope' => Map::EDIT_OWNER]);
        $secret = $this->makeMap($owner, ['title' => '秘密', 'scope' => Map::SCOPE_GROUP, 'group_id' => $camp->id]);
        $this->actingAs($owner)->postJson("/map/{$map->id}/pins/group/{$camp->id}", ['lat' => 36.587, 'lng' => 138.508])->assertOk();
        $this->actingAs($owner)->postJson("/map/{$secret->id}/pins/group/{$camp->id}", ['lat' => 36.5, 'lng' => 138.5])->assertOk();

        // グループのページ: 見られるマップの場所だけ。地図のマップはタイルのひな形を渡す
        $this->actingAs($other)->get("/groups/{$camp->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->has('priv8Page.mapPlaces.places', 1)
            ->where('priv8Page.mapPlaces.places.0.title', '2027map')
            ->where('priv8Page.mapPlaces.places.0.href', "/map/{$map->id}?pin=group%3A{$camp->id}")
            ->where('priv8Page.mapPlaces.places.0.tiles.url', config('priv8.map.tile_url'))
            ->where('priv8Page.mapPlaces.places.0.tiles.attribution', '© OpenStreetMap contributors')
            ->etc());
        $this->actingAs($me)->get("/groups/{$camp->id}")->assertInertia(fn (AssertableInertia $p) => $p->has('priv8Page.mapPlaces.places', 2)->etc());

        // メンバーのページ: 置かれていなければ、本人には置きに行く口、ほかの人には無い
        $this->actingAs($me)->get("/member/{$me->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->has('priv8Page.mapPlaces.places', 0)
            ->where('priv8Page.mapPlaces.placeHref', fn (?string $href) => $href !== null && str_contains($href, 'pin=member%3A'.$me->id))
            ->etc());
        $this->actingAs($other)->get("/member/{$me->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('priv8Page.mapPlaces.placeHref', null)->etc());

        // 画像のマップは、画像の上の割合の位置
        $this->actingAs($owner)->post("/map/{$map->id}/background", ['image' => UploadedFile::fake()->image('org.png', 400, 200)], self::JSON)->assertCreated();
        $this->actingAs($owner)->postJson("/map/{$map->id}/pins/member/{$me->id}", ['lat' => -25, 'lng' => 50])->assertOk();
        $this->actingAs($other)->get("/member/{$me->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->where('priv8Page.mapPlaces.places.0.image.x', 50)
            ->where('priv8Page.mapPlaces.places.0.image.y', 50)
            ->etc());

        // マップが切られていれば出さない
        config(['priv8.maps' => false]);
        $this->actingAs($other)->get("/groups/{$camp->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('priv8Page.mapPlaces', null)->etc());
    }

    public function test_a_pasted_map_link_becomes_a_card_only_for_those_who_can_see_the_map(): void
    {
        $camp = Group::factory()->create(['name' => 'センターキャンプ']);
        $owner = Member::factory()->create();
        $outsider = Member::factory()->create();
        $this->join($owner, $camp);
        $map = $this->makeMap($owner, ['title' => '2027map']);
        $secret = $this->makeMap($owner, ['title' => '秘密', 'scope' => Map::SCOPE_GROUP, 'group_id' => $camp->id]);
        $line = $this->addFeature($owner, $map, [
            'name' => '電源ケーブル', 'groupId' => $camp->id, 'icon' => '⚡', 'kind' => 'line',
            'geometry' => ['type' => 'LineString', 'coordinates' => [[138.50, 36.58], [138.52, 36.60]]],
        ]);
        $this->actingAs($owner)->postJson("/map/{$map->id}/pins/group/{$camp->id}", ['lat' => 36.587, 'lng' => 138.508])->assertOk();
        $this->actingAs($owner)->postJson("/map/{$secret->id}/pins/group/{$camp->id}", ['lat' => 36.5, 'lng' => 138.5])->assertOk();

        // オブジェクト: 名前・担当グループ・形の真ん中の窓
        $card = $this->actingAs($outsider)->getJson("/map/{$map->id}/card?f={$line}")->assertOk()->json('card');
        $this->assertSame(['feature', '電源ケーブル', 'センターキャンプ', '⚡', '2027map'], [$card['kind'], $card['name'], $card['note'], $card['icon'], $card['mapTitle']]);
        $this->assertEqualsWithDelta(36.59, $card['window']['lat'], 0.0001);
        $this->assertEqualsWithDelta(138.51, $card['window']['lng'], 0.0001);
        $this->assertSame(config('priv8.map.tile_url'), $card['window']['tiles']['url']);

        // グループのピン
        $this->actingAs($outsider)->getJson("/map/{$map->id}/card?pin=group:{$camp->id}")->assertOk()
            ->assertJsonPath('card.kind', 'group')->assertJsonPath('card.name', 'センターキャンプ');
        // 置かれていない・無いもの・マップだけ
        $this->actingAs($outsider)->getJson("/map/{$map->id}/card?pin=member:{$outsider->id}")->assertOk()->assertJsonPath('card.missing', true);
        $this->actingAs($outsider)->getJson("/map/{$map->id}/card?f=999999")->assertOk()->assertJsonPath('card.missing', true);
        $this->actingAs($outsider)->getJson("/map/{$map->id}/card")->assertOk()->assertJsonPath('card.kind', 'map');

        // 見られないマップは中身を出さない
        $this->actingAs($outsider)->getJson("/map/{$secret->id}/card?pin=group:{$camp->id}")->assertNotFound()->assertJsonMissingPath('card');
        $this->actingAs($owner)->getJson("/map/{$secret->id}/card?pin=group:{$camp->id}")->assertOk()->assertJsonPath('card.name', 'センターキャンプ');
    }

    public function test_map_links_in_a_diary_body_are_read_from_our_own_site_only(): void
    {
        config(['app.url' => 'https://sns.example']);
        $this->assertSame([
            [3, 'feature', 12],
            [3, 'group', 5],
            [4, 'member', 7],
        ], MapDiaryLinks::parse("ここ https://sns.example/map/3?f=12 と /map/3?pin=group%3A5、(https://sns.example/map/4?pin=member:7)\n"
            .'よそ https://other.example/map/9?f=1 ・マップだけ https://sns.example/map/3 ・同じもの https://sns.example/map/3?f=12'));
    }

    public function test_diaries_linking_a_place_show_on_the_map_within_their_visibility(): void
    {
        config(['app.url' => 'http://localhost']);
        $owner = Member::factory()->create();
        $friend = Member::factory()->create();
        $other = Member::factory()->create();
        $owner->friendships()->attach($friend->id, ['created_at' => now()]);
        $friend->friendships()->attach($owner->id, ['created_at' => now()]);
        $map = $this->makeMap($owner, ['title' => '2027map']);
        $f = $this->addFeature($owner, $map, ['name' => '発電機A']);

        $open = Diary::factory()->for($owner, 'member')->create(['title' => 'みんなへ', 'body' => "設置した http://localhost/map/{$map->id}?f={$f}", 'visibility' => Visibility::Members]);
        DiaryImage::factory()->for($open)->create();
        $friendsOnly = Diary::factory()->for($owner, 'member')->create(['title' => 'フレンドへ', 'body' => "/map/{$map->id}?f={$f}", 'visibility' => Visibility::Friends]);
        $this->assertDatabaseCount('priv8_map_diary_links', 2);

        // 見る人の読める日記だけ
        $this->actingAs($other)->getJson("/map/{$map->id}/diaries?target=feature:{$f}")->assertOk()
            ->assertJsonCount(1, 'diaries')->assertJsonPath('diaries.0.title', 'みんなへ');
        $this->actingAs($friend)->getJson("/map/{$map->id}/diaries?target=feature:{$f}")->assertOk()
            ->assertJsonCount(2, 'diaries')->assertJsonPath('diaries.0.title', 'フレンドへ');
        $this->actingAs($other)->getJson("/map/{$map->id}/diaries?target=evil")->assertStatus(422);

        // マップの画面: 写真のある場所（写真は写真のある日記から）
        $this->actingAs($other)->get("/map/{$map->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->has('diaryPlaces', 1)
            ->where('diaryPlaces.0.target', "feature:{$f}")
            ->where('diaryPlaces.0.count', 1)
            ->where('diaryPlaces.0.photoUrl', fn ($url) => is_string($url) && $url !== '')
            ->etc());

        // 本文を直すと結び付きも変わる。消すと消える
        $friendsOnly->update(['body' => '書き直した']);
        $this->assertDatabaseCount('priv8_map_diary_links', 1);
        $open->delete();
        $this->assertDatabaseCount('priv8_map_diary_links', 0);
    }

    public function test_anyone_who_sees_the_map_can_stick_a_note_and_reply_and_its_author_or_editor_resolves_it(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $other = Member::factory()->create();
        $camp = Group::factory()->create();
        $this->join($owner, $camp);
        $map = $this->makeMap($owner, ['edit_scope' => Map::EDIT_OWNER]);
        $secret = $this->makeMap($owner, ['scope' => Map::SCOPE_GROUP, 'group_id' => $camp->id]);

        // 編集できない人でも、見られれば貼れる
        $note = $this->actingAs($viewer)->postJson("/map/{$map->id}/notes", ['lat' => 36.5, 'lng' => 138.5, 'body' => ' ここに水場がほしい '])
            ->assertCreated()->assertJsonPath('note.body', 'ここに水場がほしい')->assertJsonPath('note.canManage', true)->json('note.id');
        $this->actingAs($viewer)->postJson("/map/{$secret->id}/notes", ['lat' => 1, 'lng' => 1, 'body' => 'x'])->assertNotFound();
        $this->actingAs($viewer)->postJson("/map/{$map->id}/notes", ['lat' => 1, 'lng' => 1, 'body' => ''])->assertUnprocessable();

        // 返信はだれでも。消せるのは書いた人と編集できる人
        $reply = $this->actingAs($other)->postJson("/map/{$map->id}/notes/{$note}/replies", ['body' => '賛成'])
            ->assertCreated()->assertJsonCount(1, 'note.replies')->json('note.replies.0.id');
        $this->actingAs($viewer)->postJson("/map/{$map->id}/notes/{$note}/replies/{$reply}/delete")->assertForbidden();

        // 解決・動かす・消すのは、貼った人とマップを編集できる人
        $this->actingAs($other)->postJson("/map/{$map->id}/notes/{$note}/resolve")->assertForbidden();
        $this->actingAs($other)->postJson("/map/{$map->id}/notes/{$note}", ['lat' => 2, 'lng' => 2])->assertForbidden();
        $this->actingAs($owner)->postJson("/map/{$map->id}/notes/{$note}/resolve")->assertOk()
            ->assertJsonPath('note.resolvedBy.id', $owner->id);
        $this->actingAs($viewer)->postJson("/map/{$map->id}/notes/{$note}/resolve", ['resolved' => false])->assertOk()
            ->assertJsonPath('note.resolvedAt', null);
        $this->actingAs($viewer)->postJson("/map/{$map->id}/notes/{$note}", ['lat' => 36.6, 'lng' => 138.6])->assertOk()
            ->assertJsonPath('note.lat', 36.6);

        // マップの画面に出る。見る人ごとに、直せるかが変わる
        $this->actingAs($other)->get("/map/{$map->id}")->assertInertia(fn (AssertableInertia $p) => $p
            ->has('notes', 1)->where('notes.0.canManage', false)->where('notes.0.replies.0.canDelete', true)->etc());

        // 別のマップの付箋としては扱えない
        $this->actingAs($owner)->postJson("/map/{$secret->id}/notes/{$note}/resolve")->assertNotFound();

        $this->actingAs($owner)->postJson("/map/{$map->id}/notes/{$note}/delete")->assertOk();
        $this->assertDatabaseCount('priv8_map_note_replies', 0);
    }

    /** 付箋の一覧（map-note-list）は設定がオンのときだけ。既定はオフ */
    public function test_the_note_list_is_offered_only_when_switched_on(): void
    {
        $member = Member::factory()->create();
        $map = $this->makeMap($member);

        config(['priv8.map_note_list' => false]);
        $this->actingAs($member)->get("/map/{$map->id}")
            ->assertInertia(fn (AssertableInertia $p) => $p->where('noteListOn', false)->etc());

        config(['priv8.map_note_list' => true]);
        $this->actingAs($member)->get("/map/{$map->id}")
            ->assertInertia(fn (AssertableInertia $p) => $p->where('noteListOn', true)->etc());
    }

    /** priv8: アイコンの無い場所・画像の無いグループのピンには、グループのアイコンの絵文字を出す */
    public function test_places_and_pins_carry_the_group_emoji(): void
    {
        $owner = Member::factory()->create();
        $camp = Group::factory()->create(['name' => 'センターキャンプ']);
        $this->join($owner, $camp);
        GroupIcon::set($camp->id, '⛺');
        $map = $this->makeMap($owner);
        $this->addFeature($owner, $map, ['name' => '受付', 'groupId' => $camp->id]);

        $this->actingAs($owner)->get("/map/{$map->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('features.0.group.emoji', '⛺')
                ->where('groupPins.0.emoji', '⛺')
                ->etc());
    }
}

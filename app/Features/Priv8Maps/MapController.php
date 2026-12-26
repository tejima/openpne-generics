<?php

namespace App\Features\Priv8Maps;

use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8Maps\Actions\ArrangePins;
use App\Features\Priv8Maps\Actions\CreateMap;
use App\Features\Priv8Maps\Actions\CreateOrgChartSample;
use App\Features\Priv8Maps\Actions\DeleteFeature;
use App\Features\Priv8Maps\Actions\DeleteMap;
use App\Features\Priv8Maps\Actions\PlacePin;
use App\Features\Priv8Maps\Actions\SaveFeature;
use App\Features\Priv8MemberNames\MemberNames;
use App\Files\FileResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Concerns\PostImageRules;
use App\Models\File;
use App\Models\Group;
use App\Models\Member;
use App\Support\Feature;
use App\Support\Priv8Query;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * priv8: マップ（/map、2026-12-08）。OpenStreetMap の上に
 * ピン・線・面を置き、施設・設備・区画などを、担当のグループに結び付けて残す。
 * SNS の枠の外の専用の画面で、地図の上の操作はその場で JSON を返す。
 */
class MapController extends Controller
{
    /** マップに出すメンバーの上限 */
    private const MAX_MEMBER_PINS = 2000;

    private const LIST_LIMIT = 200;

    private const MAX_FEATURES = 3000;

    private const HISTORY_LIMIT = 200;

    /** 本文の `#map:名前` から来たとき。その場所のマップを、そのピンを選んで開く。見つからなければ一覧で知らせる */
    public function go(Request $request, MapTagResolver $resolver): RedirectResponse
    {
        $member = $this->member($request);
        $name = mb_substr(Str::trim(Priv8Query::text($request, 'name')), 0, 200);
        $hit = $name === '' ? null : $resolver->resolve($member, $name);
        if ($hit === null) {
            return redirect('/map?'.http_build_query(['notFound' => $name]));
        }
        $query = isset($hit['feature']) ? ['f' => $hit['feature']] : ['pin' => $hit['pin'] ?? ''];

        return redirect("/map/{$hit['mapId']}?".http_build_query($query));
    }

    /** 組織図のサンプル（この SNS のグループとメンバーを、組織図の下書きの上に置いたマップ）を作って開く */
    public function createOrgChartSample(Request $request, CreateOrgChartSample $create): RedirectResponse
    {
        $map = $create($this->member($request));

        return redirect("/map/{$map->id}");
    }

    public function index(Request $request): InertiaResponse
    {
        $member = $this->member($request);
        $group = $request->integer('group');

        $query = MapAccess::visible($member)->with(['group:id,name', 'owner.avatar.file'])->withCount('features');
        $filter = null;
        if ($group > 0) {
            $query->where(fn ($q) => $q->where('group_id', $group)->orWhere('edit_group_id', $group));
            $filter = ['id' => $group, 'name' => (string) Group::query()->whereKey($group)->value('name')];
        }

        return Inertia::render('maps/index', [
            'maps' => $query->orderByDesc('updated_at')->orderByDesc('id')->limit(self::LIST_LIMIT)->get()
                ->map(fn (Map $m) => [
                    'id' => (int) $m->id,
                    'title' => $m->title,
                    'description' => $m->description ?? '',
                    'scope' => $m->scope,
                    'group' => $m->group ? ['id' => (int) $m->group->id, 'name' => $m->group->name] : null,
                    'owner' => $m->owner ? MemberNames::ref($m->owner) : null,
                    'featureCount' => (int) $m->features_count,
                    'updatedAt' => $m->updated_at?->toIso8601String(),
                ])->values()->all(),
            'filter' => $filter,
            'notFound' => mb_substr(Str::trim(Priv8Query::text($request, 'notFound')), 0, 200) ?: null,
        ]);
    }

    public function store(Request $request, CreateMap $create): RedirectResponse
    {
        $member = $this->member($request);
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'groupId' => ['nullable', 'integer'],
            'background' => ['nullable', Rule::in(Map::BACKGROUNDS)],
        ]);
        $groupId = (int) ($data['groupId'] ?? 0);
        $inGroup = MapAccess::inGroup($member, $groupId);

        $map = $create($member, Str::trim((string) ($data['title'] ?? '')) ?: '無題のマップ', $inGroup ? $groupId : null);

        // 画像のマップは、開いたら設定で画像を選んでもらう（画像が来るまでは地図のまま）
        return redirect(($data['background'] ?? null) === Map::BACKGROUND_IMAGE ? "/map/{$map->id}?setup=image" : "/map/{$map->id}");
    }

    public function show(Request $request, Map $map): InertiaResponse
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canView($member, $map), 404);
        $map->loadMissing(['group:id,name', 'editGroup:id,name', 'owner.avatar.file']);

        $canEdit = MapAccess::canEdit($member, $map);
        $groupIds = MapAccess::groupIdsOf($member);
        $features = MapFeature::query()
            ->where('map_id', $map->id)
            ->with(['group:id,name', 'creator.avatar.file', 'updater.avatar.file'])
            ->orderBy('id')
            ->limit(self::MAX_FEATURES)
            ->get();

        return Inertia::render('maps/show', [
            'map' => $this->mapPayload($map),
            'layers' => $map->layers()->get()->map(fn (MapLayer $l) => $this->layerPayload($l))->values()->all(),
            'features' => $this->featurePayloads($member, $map, $features, $canEdit, $groupIds),
            'groupPins' => $this->groupPins($map, $canEdit, $groupIds),
            'memberPins' => $this->memberPins($map, $member, $canEdit),
            // 日記のある場所（みんなの写真の層・ここでの日記）
            'diaryPlaces' => MapDiaryLinks::places($member, $map),
            // 地図の上の付箋（map-sticky-notes）
            'notes' => MapNoteController::notesOf($map, $member, $canEdit),
            'flowOn' => Feature::GroupTalk->enabled(),
            'canEdit' => $canEdit,
            'canManage' => MapAccess::canManage($member, $map),
            'myGroupIds' => $groupIds,
            'groups' => Group::query()->orderBy('name')->limit(1000)->get(['id', 'name'])
                ->map(fn (Group $g) => ['id' => (int) $g->id, 'name' => $g->name])->values()->all(),
            'noteListOn' => (bool) config('priv8.map_note_list'),
            'noteSocialOn' => (bool) config('priv8.map_note_social'),
            'setup' => $request->query('setup') === 'image' && $map->background === Map::BACKGROUND_OSM,
            // 開いている間にほかの人の変更を取り込む（polish-map-live、live()）
            'live' => ['stamp' => $this->liveStamp($map), 'lastChangeId' => $this->lastChangeId($map)],
            'defaults' => [
                'centerLat' => (float) config('priv8.map.center_lat'),
                'centerLng' => (float) config('priv8.map.center_lng'),
                'zoom' => (int) config('priv8.map.zoom'),
                'maxZoom' => (int) config('priv8.map.max_zoom'),
                'tileUrl' => (string) config('priv8.map.tile_url'),
                'tileAttribution' => (string) config('priv8.map.tile_attribution'),
            ],
        ]);
    }

    /**
     * 開いている画面が数秒おきに尋ねる（polish-map-live）。版の印（stamp）が変わっていなければ印だけを、
     * 変わっていればオブジェクト・ピン・付箋のいまの姿と、after より後のほかの人の変更（知らせる分）を返す。
     */
    public function live(Request $request, Map $map): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canView($member, $map), 404);
        $stamp = $this->liveStamp($map);
        if ($request->query('stamp') === $stamp) {
            return response()->json(['stamp' => $stamp, 'changed' => false]);
        }

        $canEdit = MapAccess::canEdit($member, $map);
        $groupIds = MapAccess::groupIdsOf($member);
        $features = MapFeature::query()
            ->where('map_id', $map->id)
            ->with(['group:id,name', 'creator.avatar.file', 'updater.avatar.file'])
            ->orderBy('id')
            ->limit(self::MAX_FEATURES)
            ->get();
        $after = max(0, (int) $request->query('after', '0'));
        $recent = MapChange::query()
            ->where('map_id', $map->id)
            ->where('id', '>', $after)
            ->where(fn ($w) => $w->whereNull('member_id')->orWhere('member_id', '!=', $member->getKey()))
            ->whereIn('target_kind', ['feature', 'group', 'member'])
            ->with('member:id,name')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(fn (MapChange $c) => [
                'who' => MemberNames::decorated($c->member),
                'name' => $c->target_name,
                'action' => $c->action,
            ])->values()->all();

        return response()->json([
            'stamp' => $stamp,
            'changed' => true,
            'lastChangeId' => $this->lastChangeId($map),
            'recent' => $recent,
            'features' => $this->featurePayloads($member, $map, $features, $canEdit, $groupIds),
            'groupPins' => $this->groupPins($map, $canEdit, $groupIds),
            'memberPins' => $this->memberPins($map, $member, $canEdit),
            'notes' => MapNoteController::notesOf($map, $member, $canEdit),
        ]);
    }

    private function lastChangeId(Map $map): int
    {
        return (int) MapChange::query()->where('map_id', $map->id)->max('id');
    }

    /** 履歴に残る変更（オブジェクト・ピン）と、履歴に残らない付箋・返信の変化から作る印 */
    private function liveStamp(Map $map): string
    {
        $notes = MapNote::query()->where('map_id', $map->id)->selectRaw('count(*) as c, max(updated_at) as u')->first();
        $replies = MapNoteReply::query()
            ->whereIn('note_id', MapNote::query()->where('map_id', $map->id)->select('id'))
            ->selectRaw('count(*) as c, max(id) as m')->first();

        return md5((string) json_encode([$this->lastChangeId($map), $notes?->getAttribute('c'), $notes?->getAttribute('u'), $replies?->getAttribute('c'), $replies?->getAttribute('m')]));
    }

    /** マップの設定（名前・説明・初期の表示位置・背景の地図・閲覧と編集の範囲）。 */
    public function settings(Request $request, Map $map): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canManage($member, $map), 404);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'scope' => ['required', Rule::in(Map::SCOPES)],
            'groupId' => ['nullable', 'integer', 'exists:groups,id', 'required_if:scope,group'],
            'editScope' => ['required', Rule::in(Map::EDIT_SCOPES)],
            'editGroupId' => ['nullable', 'integer', 'exists:groups,id', 'required_if:editScope,group'],
            'background' => ['sometimes', Rule::in(Map::BACKGROUNDS)],
            'pinMode' => ['sometimes', Rule::in(Map::PIN_MODES)],
            'pinSize' => ['sometimes', Rule::in(Map::PIN_SIZES)],
            'pinZoom' => ['sometimes', 'nullable', 'numeric', 'between:-10,30'],
            'centerLat' => ['required', 'numeric', 'between:-90,90'],
            'centerLng' => ['required', 'numeric', 'between:-180,180'],
            'zoom' => ['required', 'integer', 'between:1,20'],
            'tileUrl' => ['nullable', 'string', 'max:500', 'starts_with:https://', function (string $attr, mixed $value, \Closure $fail) {
                foreach (['{z}', '{x}', '{y}'] as $part) {
                    if (is_string($value) && $value !== '' && ! str_contains($value, $part)) {
                        $fail('タイルの URL には {z}・{x}・{y} を入れてください');

                        return;
                    }
                }
            }],
            'tileAttribution' => ['nullable', 'string', 'max:500'],
        ], [], ['title' => 'マップの名前']);

        $background = $data['background'] ?? $map->background;
        if ($background === Map::BACKGROUND_IMAGE && MapImages::background($map) === null) {
            throw ValidationException::withMessages(['background' => '背景の画像をアップロードしてください']);
        }
        $before = MapHistory::mapSnapshot($map);
        $map->update([
            'background' => $background,
            'pin_mode' => $data['pinMode'] ?? $map->pin_mode,
            'pin_size' => $data['pinSize'] ?? $map->pin_size,
            'pin_zoom' => array_key_exists('pinZoom', $data) ? ($data['pinZoom'] === null ? null : round((float) $data['pinZoom'], 2)) : $map->pin_zoom,
            'title' => Str::trim($data['title']),
            'description' => Str::trim((string) ($data['description'] ?? '')) ?: null,
            'scope' => $data['scope'],
            'group_id' => $data['scope'] === Map::SCOPE_GROUP ? (int) $data['groupId'] : null,
            'edit_scope' => $data['editScope'],
            'edit_group_id' => $data['editScope'] === Map::EDIT_GROUP ? (int) $data['editGroupId'] : null,
            'center_lat' => round((float) $data['centerLat'], 7),
            'center_lng' => round((float) $data['centerLng'], 7),
            'zoom' => (int) $data['zoom'],
            'tile_url' => Str::trim((string) ($data['tileUrl'] ?? '')) ?: null,
            'tile_attribution' => Str::trim((string) ($data['tileAttribution'] ?? '')) ?: null,
        ]);
        MapHistory::record($map, 'map', (int) $map->id, $map->title, 'update', $member, $before, MapHistory::mapSnapshot($map));

        return response()->json(['map' => $this->mapPayload($map->refresh()->load(['group:id,name', 'editGroup:id,name', 'owner.avatar.file']))]);
    }

    public function destroy(Request $request, Map $map, DeleteMap $delete): RedirectResponse
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canManage($member, $map), 404);
        $delete($map);

        return redirect('/map');
    }

    public function storeLayer(Request $request, Map $map): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canManage($member, $map), 404);
        $data = $this->validateLayer($request);
        $layer = $map->layers()->create($data + ['position' => (int) $map->layers()->max('position') + 1]);
        MapHistory::record($map, 'layer', (int) $layer->id, $layer->name, 'create', $member, [], MapHistory::layerSnapshot($layer));
        $map->touch();

        return response()->json(['layer' => $this->layerPayload($layer)], 201);
    }

    public function updateLayer(Request $request, Map $map, int $layer): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canManage($member, $map), 404);
        $row = $this->layerOf($map, $layer);
        $before = MapHistory::layerSnapshot($row);
        $row->update($this->validateLayer($request));
        MapHistory::record($map, 'layer', (int) $row->id, $row->name, 'update', $member, $before, MapHistory::layerSnapshot($row));
        $map->touch();

        return response()->json(['layer' => $this->layerPayload($row)]);
    }

    /** レイヤーの並び。ids の順に position を振り直す。 */
    public function orderLayers(Request $request, Map $map): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canManage($member, $map), 404);
        $data = $request->validate(['ids' => ['required', 'array', 'max:200'], 'ids.*' => ['integer']]);
        $layers = $map->layers()->get()->keyBy('id');
        $position = 0;
        foreach (array_values(array_unique(array_map('intval', $data['ids']))) as $id) {
            if ($layers->has($id)) {
                $layers[$id]->update(['position' => $position++]);
                $layers->forget($id);
            }
        }
        // 送られてこなかったものは後ろへ
        foreach ($layers as $rest) {
            $rest->update(['position' => $position++]);
        }

        return response()->json(['layers' => $map->layers()->get()->map(fn (MapLayer $l) => $this->layerPayload($l))->values()->all()]);
    }

    /** レイヤーを消す。中のオブジェクトは消さず、レイヤーなしにする。 */
    public function destroyLayer(Request $request, Map $map, int $layer): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canManage($member, $map), 404);
        $row = $this->layerOf($map, $layer);
        MapHistory::record($map, 'layer', (int) $row->id, $row->name, 'delete', $member, MapHistory::layerSnapshot($row));
        MapFeature::query()->where('layer_id', $row->id)->update(['layer_id' => null]);
        $row->delete();
        $map->touch();

        return response()->json(['ok' => true]);
    }

    public function storeFeature(Request $request, Map $map, SaveFeature $save): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canEdit($member, $map), 404);
        $data = $request->validate([
            'kind' => ['required', Rule::in(MapFeature::KINDS)],
            'geometry' => ['required', 'array'],
        ] + MapFeatureInput::rules());
        $geometry = MapGeometry::normalize($data['kind'], $data['geometry']);

        $feature = $save->create($map, $member, MapFeatureInput::attributes($map, $data) + [
            'kind' => $data['kind'],
            'geometry' => $geometry,
        ]);

        return response()->json(['feature' => $this->featureJson($member, $map, $feature)], 201);
    }

    /** 情報か形（geometry）か、送られてきたものだけを書き換える。 */
    public function updateFeature(Request $request, Map $map, int $feature, SaveFeature $save): JsonResponse
    {
        $member = $this->member($request);
        $row = $this->featureOf($map, $feature);
        abort_unless(MapAccess::canView($member, $map), 404);
        abort_unless(MapAccess::canEditFeature($member, $map, $row), 403);
        $data = $request->validate(['geometry' => ['sometimes', 'array']] + MapFeatureInput::rules());

        $attributes = MapFeatureInput::attributes($map, $data, $row);
        if (array_key_exists('geometry', $data)) {
            $attributes['geometry'] = MapGeometry::normalize($row->kind, $data['geometry']);
        }
        $save->update($map, $row, $member, $attributes);

        return response()->json(['feature' => $this->featureJson($member, $map, $row->refresh())]);
    }

    public function destroyFeature(Request $request, Map $map, int $feature, DeleteFeature $delete): JsonResponse
    {
        $member = $this->member($request);
        $row = $this->featureOf($map, $feature);
        abort_unless(MapAccess::canView($member, $map), 404);
        abort_unless(MapAccess::canEditFeature($member, $map, $row), 403);
        $delete($map, $row, $member);

        return response()->json(['ok' => true]);
    }

    public function uploadImage(Request $request, Map $map, int $feature, MapImages $images): JsonResponse
    {
        $member = $this->member($request);
        $row = $this->featureOf($map, $feature);
        abort_unless(MapAccess::canView($member, $map), 404);
        abort_unless(MapAccess::canEditFeature($member, $map, $row), 403);
        $request->validate(['image' => ['required', ...PostImageRules::imageRule()]], [], ['image' => '画像']);
        if (MapImages::forFeatures([(int) $row->id])->get((int) $row->id, collect())->count() >= MapImages::MAX_PER_FEATURE) {
            throw ValidationException::withMessages(['image' => '写真は '.MapImages::MAX_PER_FEATURE.' 枚までです']);
        }

        $file = $images->store($row, $request->file('image'));
        MapHistory::record($map, 'feature', (int) $row->id, $row->name, 'image_add', $member, [], ['image' => $file->name]);
        $row->forceFill(['updated_by' => $member->getKey()])->touch();

        return response()->json(['feature' => $this->featureJson($member, $map, $row->refresh())], 201);
    }

    public function destroyImage(Request $request, Map $map, int $feature, string $name): JsonResponse
    {
        $member = $this->member($request);
        $row = $this->featureOf($map, $feature);
        abort_unless(MapAccess::canView($member, $map), 404);
        abort_unless(MapAccess::canEditFeature($member, $map, $row), 403);
        $file = MapImages::find($row, $name);
        abort_if($file === null, 404);
        $file->delete();
        MapHistory::record($map, 'feature', (int) $row->id, $row->name, 'image_delete', $member, ['image' => $name]);
        $row->forceFill(['updated_by' => $member->getKey()])->touch();

        return response()->json(['feature' => $this->featureJson($member, $map, $row->refresh())]);
    }

    /** オブジェクトの写真。そのマップを見られる人にだけ出す。 */
    public function image(Request $request, Map $map, int $feature, string $name, FileResponse $responses): Response
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canView($member, $map), 404);
        $file = MapImages::find($this->featureOf($map, $feature), $name);
        abort_unless($file !== null && FileResponse::isRaster($file), 404);

        return $responses->send($request, $file, ['Cache-Control' => 'private, max-age=0, must-revalidate']);
    }

    /**
     * グループ・メンバーのピンを置く・動かす（lat・lng）か、「未配置」に戻す（どちらも null）。
     * マップを編集できる人と、グループならそのメンバー、メンバーなら本人ができる。
     */
    public function pin(Request $request, Map $map, string $kind, int $id, PlacePin $place): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canView($member, $map), 404);
        $names = $this->pinTargets($map, $member, $kind, [$id]);
        abort_unless($this->pinTargetExists($kind, $id), 404);
        abort_unless(isset($names[$id]), 403);
        $data = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
        ]);

        $pin = $place($map, $kind, $id, $names[$id], $member, isset($data['lat']) ? (float) $data['lat'] : null, isset($data['lng']) ? (float) $data['lng'] : null);

        return response()->json(['position' => $pin ? ['lat' => $pin->lat, 'lng' => $pin->lng] : null]);
    }

    /** 未配置のグループ・メンバーを、まとめて地図に置く。置けないもの・置いてあるものは飛ばす。 */
    public function arrangePins(Request $request, Map $map, string $kind, ArrangePins $arrange): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canView($member, $map), 404);
        $data = $request->validate([
            'pins' => ['required', 'array', 'max:1000'],
            'pins.*.id' => ['required', 'integer'],
            'pins.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'pins.*.lng' => ['required', 'numeric', 'between:-180,180'],
        ]);
        $pins = array_map(fn (array $p) => ['id' => (int) $p['id'], 'lat' => (float) $p['lat'], 'lng' => (float) $p['lng']], $data['pins']);
        $names = $this->pinTargets($map, $member, $kind, array_column($pins, 'id'));

        return response()->json(['placed' => $arrange($map, $kind, $member, $names, $pins)]);
    }

    private function pinTargetExists(string $kind, int $id): bool
    {
        return $kind === PlacePin::MEMBER
            ? Member::query()->whereKey($id)->where('is_login_rejected', false)->exists()
            : Feature::Group->enabled() && Group::query()->whereKey($id)->exists();
    }

    /**
     * 渡した id のうち、この人が置いてよい相手の id → 名前。マップを編集できればすべて、
     * そうでなければ自分のグループ・自分だけ。グループの機能が切られていればグループは無し。
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function pinTargets(Map $map, Member $member, string $kind, array $ids): array
    {
        $canEdit = MapAccess::canEdit($member, $map);
        if ($kind === PlacePin::MEMBER) {
            $query = Member::query()->whereKey($ids)->where('is_login_rejected', false);
            if (! $canEdit) {
                $query->whereKey($member->getKey());
            }

            return $query->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])->all();
        }
        if (! Feature::Group->enabled()) {
            return [];
        }
        $query = Group::query()->whereKey($ids);
        if (! $canEdit) {
            $query->whereIn('id', MapAccess::groupIdsOf($member));
        }

        return $query->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])->all();
    }

    /** 背景の画像を置く（置き換える）。背景は画像のモードにする。 */
    public function uploadBackground(Request $request, Map $map, MapImages $images): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canManage($member, $map), 404);
        $request->validate(['image' => ['required', ...PostImageRules::imageRule()]], [], ['image' => '画像']);

        $before = MapHistory::mapSnapshot($map);
        $file = $images->storeBackground($map, $request->file('image'));
        $map->update(['background' => Map::BACKGROUND_IMAGE]);
        MapHistory::record($map, 'map', (int) $map->id, $map->title, 'update', $member, $before + ['image' => null], MapHistory::mapSnapshot($map) + ['image' => $file->name]);

        return response()->json(['map' => $this->mapPayload($map->refresh()->load(['group:id,name', 'editGroup:id,name', 'owner.avatar.file']))], 201);
    }

    /** 背景の画像。そのマップを見られる人にだけ出す。 */
    public function background(Request $request, Map $map, string $name, FileResponse $responses): Response
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canView($member, $map), 404);
        $file = MapImages::background($map);
        abort_unless($file !== null && $file->name === $name && FileResponse::isRaster($file), 404);

        // 名前は画像ごとに変わるので、長く持たせてよい（置き換えれば URL が変わる）
        return $responses->send($request, $file, ['Cache-Control' => 'private, max-age=86400']);
    }

    /** 変更の履歴（新しい順）。feature を付けると、そのオブジェクトの分だけ。 */
    public function history(Request $request, Map $map): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canView($member, $map), 404);
        $query = MapChange::query()->where('map_id', $map->id)->with('member.avatar.file')->orderByDesc('id');
        if ($request->integer('feature') > 0) {
            $query->where('target_kind', 'feature')->where('target_id', $request->integer('feature'));
        } elseif ($request->integer('group') > 0) {
            $query->where('target_kind', 'group')->where('target_id', $request->integer('group'));
        } elseif ($request->integer('member') > 0) {
            $query->where('target_kind', 'member')->where('target_id', $request->integer('member'));
        }

        return response()->json([
            'changes' => $query->limit(self::HISTORY_LIMIT)->get()->map(fn (MapChange $c) => [
                'id' => (int) $c->id,
                'targetType' => $c->target_kind,
                'targetId' => $c->target_id !== null ? (int) $c->target_id : null,
                'targetName' => $c->target_name,
                'action' => $c->action,
                'member' => $c->member ? MemberNames::ref($c->member) : null,
                'fields' => array_values(array_unique([...array_keys($c->changes['before'] ?? []), ...array_keys($c->changes['after'] ?? [])])),
                'createdAt' => $c->created_at?->toIso8601String(),
            ])->values()->all(),
        ]);
    }

    private function member(Request $request): Member
    {
        $member = $request->user();
        abort_unless($member instanceof Member, 403);

        return $member;
    }

    private function layerOf(Map $map, int $id): MapLayer
    {
        return MapLayer::query()->where('map_id', $map->id)->whereKey($id)->firstOrFail();
    }

    private function featureOf(Map $map, int $id): MapFeature
    {
        return MapFeature::query()->where('map_id', $map->id)->whereKey($id)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function validateLayer(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'icon' => ['nullable', 'string', 'max:16'],
            'visible' => ['boolean'],
        ], [], ['name' => 'レイヤーの名前']);

        return [
            'name' => Str::trim($data['name']),
            'description' => Str::trim((string) ($data['description'] ?? '')) ?: null,
            'color' => strtolower($data['color']),
            'icon' => Str::trim((string) ($data['icon'] ?? '')) ?: null,
            'visible' => (bool) ($data['visible'] ?? true),
        ];
    }

    /**
     * すべてのグループ。置いたものは位置を持ち、置いていないものは position が null（「未配置」の枠）。
     *
     * @param  list<int>  $myGroupIds
     * @return list<array<string, mixed>>
     */
    private function groupPins(Map $map, bool $canEdit, array $myGroupIds): array
    {
        if (! Feature::Group->enabled()) {
            return [];
        }
        $pins = MapGroupPin::query()->where('map_id', $map->id)->get()->keyBy('group_id');
        $groups = Group::query()->with('image')->withCount('members')->orderBy('name')->limit(1000)->get();
        // priv8: 画像の無いグループのピンは、グループのアイコンの絵文字で出す
        $emoji = GroupIcon::many($groups->modelKeys());

        return $groups
            ->map(function (Group $g) use ($pins, $canEdit, $myGroupIds, $emoji) {
                $pin = $pins->get($g->id);

                return [
                    'kind' => PlacePin::GROUP,
                    'id' => (int) $g->id,
                    'name' => $g->name,
                    'description' => mb_substr(Str::trim(strip_tags((string) $g->description)), 0, 200),
                    'imageUrl' => $g->image?->thumbnailUrl(180, 180, square: true),
                    'emoji' => $emoji[(int) $g->id] ?? null,
                    'memberCount' => (int) $g->members_count,
                    'position' => $pin ? ['lat' => $pin->lat, 'lng' => $pin->lng] : null,
                    'canMove' => $canEdit || in_array((int) $g->id, $myGroupIds, true),
                    'isMember' => in_array((int) $g->id, $myGroupIds, true),
                ];
            })->values()->all();
    }

    /**
     * すべてのメンバー（ログインを止められた人は除く）。position が null なら「未配置」。
     * 動かせるのはマップを編集できる人と本人。
     *
     * @return list<array<string, mixed>>
     */
    private function memberPins(Map $map, Member $me, bool $canEdit): array
    {
        $pins = MapMemberPin::query()->where('map_id', $map->id)->get()->keyBy('member_id');

        return Member::query()->where('is_login_rejected', false)->with('avatar.file')->orderBy('name')->limit(self::MAX_MEMBER_PINS)->get()
            ->map(function (Member $m) use ($pins, $canEdit, $me) {
                $pin = $pins->get($m->getKey());
                $ref = MemberNames::ref($m);

                return [
                    'kind' => PlacePin::MEMBER,
                    'id' => $ref['id'],
                    'name' => $ref['name'],
                    'description' => '',
                    'imageUrl' => $ref['imageUrl'],
                    'avatarColor' => $ref['avatarColor'],
                    'isAi' => $ref['isAi'],
                    'memberCount' => null,
                    'position' => $pin ? ['lat' => $pin->lat, 'lng' => $pin->lng] : null,
                    'canMove' => $canEdit || $m->is($me),
                    'isMember' => $m->is($me),
                ];
            })->values()->all();
    }

    /** その場所の「ここでの日記」（MapDiaryLinks）。?target=feature:12・group:3・member:5 */
    public function diaries(Request $request, Map $map): JsonResponse
    {
        $member = $this->member($request);
        abort_unless(MapAccess::canView($member, $map), 404);
        $target = Priv8Query::text($request, 'target');
        abort_unless(preg_match('/^(feature|group|member):(\d+)$/', $target, $m) === 1, 422);

        return response()->json(['diaries' => MapDiaryLinks::diaries($member, $map, $m[1], (int) $m[2])]);
    }

    /** 本文に貼ったリンクのカード（MapLinkCard）。見られないマップは 404 */
    public function card(Request $request, Map $map): JsonResponse
    {
        /** @var Member $member */
        $member = $request->user();
        $f = $request->query('f');
        $pin = $request->query('pin');
        $note = $request->query('note');
        $card = MapLinkCard::for($member, $map, is_string($f) && ctype_digit($f) ? (int) $f : null, is_string($pin) ? $pin : null, is_string($note) && ctype_digit($note) ? (int) $note : null);
        abort_if($card === null, 404);

        return response()->json(['card' => $card]);
    }

    /** @return array<string, mixed> */
    private function mapPayload(Map $map): array
    {
        return [
            'id' => (int) $map->id,
            'title' => $map->title,
            'description' => $map->description ?? '',
            'scope' => $map->scope,
            'group' => $map->group ? ['id' => (int) $map->group->id, 'name' => $map->group->name] : null,
            'editScope' => $map->edit_scope,
            'editGroup' => $map->editGroup ? ['id' => (int) $map->editGroup->id, 'name' => $map->editGroup->name] : null,
            'centerLat' => $map->center_lat,
            'centerLng' => $map->center_lng,
            'zoom' => $map->zoom,
            'background' => $map->background,
            'pinMode' => $map->effectivePinMode(),
            'pinSize' => $map->pin_size,
            'pinZoom' => $map->pin_zoom,
            'image' => ($bg = MapImages::background($map)) ? [
                'url' => MapImages::backgroundUrl($map, $bg),
                'width' => (int) $bg->width,
                'height' => (int) $bg->height,
            ] : null,
            'tileUrl' => $map->tile_url ?? '',
            'tileAttribution' => $map->tile_attribution ?? '',
            'effectiveTileUrl' => $map->tileUrl(),
            'effectiveTileAttribution' => $map->tileAttribution(),
            'owner' => $map->owner ? MemberNames::ref($map->owner) : null,
            'updatedAt' => $map->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function layerPayload(MapLayer $layer): array
    {
        return [
            'id' => (int) $layer->id,
            'name' => $layer->name,
            'description' => $layer->description ?? '',
            'color' => $layer->color,
            'icon' => $layer->icon ?? '',
            'visible' => $layer->visible,
            'position' => $layer->position,
        ];
    }

    private function featureJson(Member $member, Map $map, MapFeature $feature): array
    {
        $feature->load(['group:id,name', 'creator.avatar.file', 'updater.avatar.file']);

        return $this->featurePayloads($member, $map, collect([$feature]), MapAccess::canEdit($member, $map), MapAccess::groupIdsOf($member))[0];
    }

    /**
     * @param  Collection<int, MapFeature>  $features
     * @param  list<int>  $groupIds
     * @return list<array<string, mixed>>
     */
    private function featurePayloads(Member $member, Map $map, Collection $features, bool $canEdit, array $groupIds): array
    {
        $images = MapImages::forFeatures($features->pluck('id')->map(fn ($id) => (int) $id)->all());
        // priv8: 場所のアイコンが無いときに出す、グループのアイコンの絵文字（App\Features\Priv8GroupIcon）
        $groupEmoji = GroupIcon::many($features->pluck('group_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all());

        return $features->map(fn (MapFeature $f) => [
            'id' => (int) $f->id,
            'kind' => $f->kind,
            'geometry' => $f->geometry,
            'name' => $f->name,
            'category' => $f->category ?? '',
            'description' => $f->description ?? '',
            'color' => $f->color ?? '',
            'icon' => $f->icon ?? '',
            'layerId' => $f->layer_id !== null ? (int) $f->layer_id : null,
            'group' => $f->group ? ['id' => (int) $f->group->id, 'name' => $f->group->name, 'emoji' => $groupEmoji[(int) $f->group->id] ?? null] : null,
            'photos' => $images->get((int) $f->id, collect())->map(fn (File $file) => [
                'name' => $file->name,
                'url' => MapImages::url($f, $file),
                'width' => $file->width,
                'height' => $file->height,
            ])->values()->all(),
            'createdBy' => $f->creator ? MemberNames::ref($f->creator) : null,
            'updatedBy' => $f->updater ? MemberNames::ref($f->updater) : null,
            'createdAt' => $f->created_at?->toIso8601String(),
            'updatedAt' => $f->updated_at?->toIso8601String(),
            'canEdit' => MapAccess::canEditFeature($member, $map, $f, $canEdit, $groupIds),
        ])->values()->all();
    }
}

<?php

declare(strict_types=1);

namespace App\Features\Priv8Maps\Mcp;

use App\Features\Priv8Maps\Actions\SaveFeature;
use App\Features\Priv8Maps\MapAccess;
use App\Features\Priv8Maps\MapFeature;
use App\Features\Priv8Maps\MapFeatureInput;
use App\Features\Priv8Maps\MapGeometry;
use App\Features\Priv8Maps\MapWindow;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * priv8: マップに場所（ピン・線・面）を置く・直す（priv8-mcp）。確かめ方と書き方は画面と同じ（MapFeatureInput・MapGeometry・SaveFeature）で、
 * 変更はマップの履歴に残る。座標は read-map と同じ lat・lng で受け、GeoJSON（lng, lat の順）に直す。
 */
#[Name('save-map-feature')]
#[Title('Add or change a place on a map')]
#[Description('Put a place on a map you may edit, or change one (give place_id from read-map). kind point takes one point; line takes two or more in order; polygon takes three or more around its edge. Points are {lat, lng}, as read-map gives them (on a picture map, lat runs from 0 down to imageBounds.south, lng from 0 to imageBounds.east). When changing a place, only the fields you pass change; pass points to move it. The change is kept in the map history, where people can see and undo it.')]
class SaveMapFeatureTool extends MapTool
{
    public function handle(Request $request, SaveFeature $save): Response|ResponseFactory
    {
        $member = $this->member($request);
        if ($refusal = $this->writeRefusal($member)) {
            return $refusal;
        }
        $input = self::trimmed($request, ['map_id', 'place_id', 'kind', 'points', 'name', 'category', 'description', 'color', 'layer_id']);
        $validated = Validator::make($input, [
            'map_id' => ['required', 'integer', 'min:1'],
            'place_id' => ['nullable', 'integer', 'min:1'],
            'kind' => ['required_without:place_id', Rule::in(MapFeature::KINDS)],
            'points' => ['required_without:place_id', 'array', 'min:1'],
            'points.*.lat' => ['required', 'numeric'],
            'points.*.lng' => ['required', 'numeric'],
            'layer_id' => ['sometimes', 'nullable', 'integer'],
        ])->validate();
        $map = $this->findVisible($member, (int) $validated['map_id']);
        if ($map === null) {
            return $this->refused();
        }

        // 画面と同じ名前の項目にして、同じ確かめ方を通す
        $data = [];
        foreach (['name' => 'name', 'category' => 'category', 'description' => 'description', 'color' => 'color', 'layer_id' => 'layerId'] as $from => $to) {
            if (array_key_exists($from, $input)) {
                $data[$to] = $input[$from];
            }
        }
        $data = Validator::make($data, MapFeatureInput::rules())->validate();

        $placeId = (int) ($validated['place_id'] ?? 0);
        if ($placeId > 0) {
            $feature = MapFeature::query()->where('map_id', $map->id)->find($placeId);
            if ($feature === null) {
                return $this->refused();
            }
            if (! MapAccess::canEditFeature($member, $map, $feature)) {
                return Response::error('You may not change this place.');
            }
            $attributes = MapFeatureInput::attributes($map, $data, $feature);
            if (isset($validated['points'])) {
                $attributes['geometry'] = self::geometry((string) $feature->kind, $validated['points']);
            }
            $feature = $save->update($map, $feature, $member, $attributes);
        } else {
            if (! MapAccess::canEdit($member, $map)) {
                return Response::error('You may not add places to this map.');
            }
            $kind = (string) $validated['kind'];
            $feature = $save->create($map, $member, MapFeatureInput::attributes($map, $data) + [
                'kind' => $kind,
                'geometry' => self::geometry($kind, $validated['points']),
            ]);
        }
        [$lat, $lng] = MapWindow::centerOf($feature->geometry) ?? [null, null];

        return Response::structured(['place' => [
            'placeId' => (int) $feature->id,
            'name' => (string) $feature->name,
            'kind' => (string) $feature->kind,
            'lat' => $lat,
            'lng' => $lng,
            'layerId' => $feature->layer_id !== null ? (int) $feature->layer_id : null,
            'category' => $feature->category,
            'description' => $feature->description ?? '',
            'url' => route('priv8.maps.show', $map).'?f='.$feature->id,
        ]]);
    }

    /**
     * @param  list<array{lat: float|int|string, lng: float|int|string}>  $points
     * @return array<string, mixed>
     */
    private static function geometry(string $kind, array $points): array
    {
        $positions = array_map(fn (array $p) => [(float) $p['lng'], (float) $p['lat']], array_values($points));
        try {
            return MapGeometry::normalize($kind, match ($kind) {
                MapFeature::KIND_POINT => ['type' => 'Point', 'coordinates' => $positions[0]],
                MapFeature::KIND_LINE => ['type' => 'LineString', 'coordinates' => $positions],
                default => ['type' => 'Polygon', 'coordinates' => [[...$positions, $positions[0]]]],
            });
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['points' => ['The points do not make a '.$kind.': '.implode(' ', $e->validator->errors()->all())]]);
        }
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'map_id' => $schema->integer()->min(1)->required()->description('The map, as mapId.'),
            'place_id' => $schema->integer()->min(1)->description('The place to change, as placeId from read-map. Leave out to add a new place.'),
            'kind' => $schema->string()->enum(MapFeature::KINDS)->description('Required for a new place.'),
            'points' => $schema->array()->items($schema->object([
                'lat' => $schema->number()->required(),
                'lng' => $schema->number()->required(),
            ]))->description('Required for a new place: one point, or the points of the line or around the polygon in order.'),
            'name' => $schema->string()->description('At most 200 characters.'),
            'category' => $schema->string()->description('At most 100 characters.'),
            'description' => $schema->string()->description('At most 10000 characters.'),
            'color' => $schema->string()->description('#rrggbb, or empty for the layer color.'),
            'layer_id' => $schema->integer()->description('A layer of this map (create-map and read-map list them), or 0 for none.'),
        ];
    }
}

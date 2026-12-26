<?php

declare(strict_types=1);

namespace App\Features\Priv8Maps\Mcp;

use App\Features\Priv8Maps\Actions\DeleteFeature;
use App\Features\Priv8Maps\MapAccess;
use App\Features\Priv8Maps\MapFeature;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/** priv8: マップの場所を消す（priv8-mcp、画面と同じ DeleteFeature）。履歴に残り、画面の履歴から戻せる。 */
#[Name('delete-map-feature')]
#[Title('Remove a place from a map')]
#[Description('Remove a place (pin, line or area) from a map you may edit. It is kept in the map history, where people can bring it back.')]
class DeleteMapFeatureTool extends MapTool
{
    public function handle(Request $request, DeleteFeature $delete): Response|ResponseFactory
    {
        $member = $this->member($request);
        if ($refusal = $this->writeRefusal($member)) {
            return $refusal;
        }
        $validated = Validator::make($request->only(['map_id', 'place_id']), [
            'map_id' => ['required', 'integer', 'min:1'],
            'place_id' => ['required', 'integer', 'min:1'],
        ])->validate();
        $map = $this->findVisible($member, (int) $validated['map_id']);
        $feature = $map === null ? null : MapFeature::query()->where('map_id', $map->id)->find((int) $validated['place_id']);
        if ($map === null || $feature === null) {
            return $this->refused();
        }
        if (! MapAccess::canEditFeature($member, $map, $feature)) {
            return Response::error('You may not remove this place.');
        }

        $delete($map, $feature, $member);

        return Response::structured(['removed' => ['placeId' => (int) $feature->id, 'name' => (string) $feature->name]]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'map_id' => $schema->integer()->min(1)->required()->description('The map, as mapId.'),
            'place_id' => $schema->integer()->min(1)->required()->description('The place, as placeId from read-map.'),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Features\Priv8Maps\Mcp;

use App\Features\Priv8Maps\Actions\WriteMapNote;
use App\Features\Priv8Maps\MapNote;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('post-map-note')]
#[Title('Put a sticky note on a map')]
#[Description('Put a sticky note on a map you may see, as yourself. Everyone who sees the map can read it and reply. To put it at a place, use the lat and lng read-map gives for that place. Writing @name notifies that member.')]
class PostMapNoteTool extends MapTool
{
    public function handle(Request $request, WriteMapNote $write): Response|ResponseFactory
    {
        $member = $this->member($request);
        if ($refusal = $this->writeRefusal($member)) {
            return $refusal;
        }
        $validated = Validator::make(self::trimmed($request, ['map_id', 'lat', 'lng', 'body']), [
            'map_id' => ['required', 'integer', 'min:1'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'body' => ['required', 'string', 'max:'.MapNote::MAX_BODY],
        ])->validate();
        $map = $this->findVisible($member, (int) $validated['map_id']);
        if ($map === null) {
            return $this->refused();
        }
        [$lat, $lng] = [(float) $validated['lat'], (float) $validated['lng']];
        $bounds = self::imageBounds($map);
        if ($bounds !== null && ($lat < $bounds['south'] || $lat > $bounds['north'] || $lng < $bounds['west'] || $lng > $bounds['east'])) {
            throw ValidationException::withMessages(['lat' => ["That point is off the picture. lat runs from {$bounds['south']} to 0 and lng from 0 to {$bounds['east']}."]]);
        }

        return Response::structured(['note' => self::note($write->create($member, $map, $lat, $lng, (string) $validated['body']))]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'map_id' => $schema->integer()->min(1)->required()->description('The map, as mapId.'),
            'lat' => $schema->number()->required()->description('Latitude, or the position down the picture (0 to imageBounds.south, negative).'),
            'lng' => $schema->number()->required()->description('Longitude, or the position across the picture (0 to imageBounds.east).'),
            'body' => $schema->string()->required()->description('The note, plain text, at most '.MapNote::MAX_BODY.' characters.'),
        ];
    }
}

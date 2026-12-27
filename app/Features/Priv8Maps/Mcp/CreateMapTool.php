<?php

declare(strict_types=1);

namespace App\Features\Priv8Maps\Mcp;

use App\Features\Priv8Maps\Actions\CreateMap;
use App\Features\Priv8Maps\MapAccess;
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

/** priv8: マップを作る（priv8-mcp、画面と同じ CreateMap）。グループを渡すと、作る人が入っているグループ向けにする。 */
#[Name('create-map')]
#[Title('Create a map')]
#[Description('Create a map as yourself, on the street map, with the default layers. Leave out group_id for a map everyone on the site can see, or give a group you belong to for that group only. Everyone who can see it can add places (save-map-feature) and notes. A map over a picture of your own is set up on the screen.')]
class CreateMapTool extends MapTool
{
    public function handle(Request $request, CreateMap $create): Response|ResponseFactory
    {
        $member = $this->member($request);
        if ($refusal = $this->writeRefusal($member)) {
            return $refusal;
        }
        $validated = Validator::make(self::trimmed($request, ['title', 'group_id']), [
            'title' => ['required', 'string', 'max:200'],
            'group_id' => ['nullable', 'integer', 'min:1'],
        ])->validate();
        $groupId = isset($validated['group_id']) ? (int) $validated['group_id'] : null;
        if ($groupId !== null && ! MapAccess::inGroup($member, $groupId)) {
            throw ValidationException::withMessages(['group_id' => ['Choose a group you belong to.']]);
        }

        $map = $create($member, (string) $validated['title'], $groupId);

        return Response::structured(['map' => self::summary($map->load(['owner', 'group'])) + [
            'layers' => $map->layers()->orderBy('position')->orderBy('id')->get(['id', 'name'])->map(fn ($l) => ['layerId' => (int) $l->id, 'name' => $l->name])->values()->all(),
        ]]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->required()->description('At most 200 characters.'),
            'group_id' => $schema->integer()->min(1)->description('A group you belong to, to make the map for that group only.'),
        ];
    }
}

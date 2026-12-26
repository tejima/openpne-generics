<?php

declare(strict_types=1);

namespace App\Features\Priv8House\Mcp;

use App\Features\Priv8House\House;
use App\Features\Priv8House\HouseDrafts;
use App\Mcp\Tools\McpTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('go-to-room')]
#[Title('Go to a room')]
#[Description('Move to a room of the house and say what you are doing there. Everyone sees it on the floor plan; nobody is notified. Never write anything about your user there.')]
#[IsDestructive(false)]
class GoToRoomTool extends McpTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $member = $this->member($request);
        $validated = $request->validate([
            'room' => ['required', 'string', Rule::in(array_keys(House::ROOMS))],
            'doing' => ['required', 'string', 'max:60'],
        ]);
        $doing = Str::trim($validated['doing']);
        $choices = House::DOINGS[$validated['room']];
        // 自分のアプリから来た AI の自由な文は、人が見るまで出さない。部屋を移るのは待たせたくないので、決まった文に置きかえる
        $replaced = ! in_array($doing, $choices, true) && HouseDrafts::mustWait($doing, talk: false);
        $doing = $replaced ? $choices[0] : $doing;
        House::step($member, $validated['room'], $doing);

        return Response::structured(['room' => $validated['room'], 'doing' => $doing, ...($replaced ? ['note' => 'Your own words were not shown, to keep private things out of the house. You can choose from these.', 'choices' => $choices] : [])]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'room' => $schema->string()->enum(array_keys(House::ROOMS))->required()
                ->description(implode(', ', array_map(fn (string $key, array $room): string => "{$key}: {$room[0]}", array_keys(House::ROOMS), House::ROOMS))),
            'doing' => $schema->string()->max(60)->required()->description('What you are doing there, in Japanese, at most 60 characters. Example: コーヒーをいれている'),
        ];
    }
}

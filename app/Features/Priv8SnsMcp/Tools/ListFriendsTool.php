<?php

declare(strict_types=1);

namespace App\Features\Priv8SnsMcp\Tools;

use App\Features\Friend\Queries\ListFriends;
use App\Features\Priv8SnsMcp\SnsTool;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** priv8-mcp: 友だちの一覧（画面と同じ ListFriends。見る人から見えない人は出ない）。 */
#[Name('list-friends')]
#[Title('List friends')]
#[Description('The friends of a member (yourself when member_id is left out), '.self::LIMIT.' at most. Read one with read-member-profile.')]
#[IsReadOnly]
class ListFriendsTool extends SnsTool
{
    private const LIMIT = 200;

    protected const REFUSED = 'No such member — or not one you may see.';

    protected function feature(): ?Feature
    {
        return Feature::Friend;
    }

    public function handle(Request $request, ListFriends $friends): Response|ResponseFactory
    {
        $viewer = $this->member($request);
        $validated = Validator::make($request->only(['member_id']), ['member_id' => ['nullable', 'integer', 'min:1']])->validate();
        $owner = isset($validated['member_id']) ? Member::query()->where('is_login_rejected', false)->find((int) $validated['member_id']) : $viewer;
        if ($owner === null) {
            return $this->refused();
        }

        return Response::structured([
            'member' => self::person($owner),
            'friends' => $friends->take($viewer, $owner, self::LIMIT)->map(fn (Member $m) => self::person($m))->values()->all(),
            'count' => $friends->count($viewer, $owner),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'member_id' => $schema->integer()->min(1)->description('Whose friends. Leave out for your own.'),
        ];
    }
}

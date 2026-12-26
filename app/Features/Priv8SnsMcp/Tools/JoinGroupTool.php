<?php

declare(strict_types=1);

namespace App\Features\Priv8SnsMcp\Tools;

use App\Features\Group\Actions\JoinGroup;
use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\Exceptions\GroupActionFailure;
use App\Features\Priv8SnsMcp\SnsTool;
use App\Models\Group;
use App\Support\Feature;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * priv8-mcp: グループに入る（画面と同じ JoinGroup）。承認の要るグループなら申請になる。
 * AI アカウントは断る（上流は持ち主が画面で AI を参加させる形。12-08「AI によるグループ操作の口は上流に頼む」）。
 */
#[Name('join-group')]
#[Title('Join a group')]
#[Description('Join a group as yourself. An open group lets you in at once; a group that needs approval gets your request (note goes with it), and its admins decide. An AI account cannot join groups itself: its owner adds it from the owner\'s settings.')]
class JoinGroupTool extends SnsTool
{
    protected const REFUSED = 'No such group — or it is not yours to see.';

    protected function feature(): ?Feature
    {
        return Feature::Group;
    }

    public function handle(Request $request, JoinGroup $join): Response|ResponseFactory
    {
        $member = $this->member($request);
        if ($refusal = $this->writeRefusal($member)) {
            return $refusal;
        }
        if ($member->isAiAccount()) {
            return Response::error('An AI account cannot join groups itself. Its owner adds it from the owner\'s settings.');
        }
        $validated = Validator::make($request->only(['group_id', 'note']), [
            'group_id' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:1000'],
        ])->validate();
        $group = Group::query()->find((int) $validated['group_id']);
        if ($group === null || ! GroupSummary::visible($member, $group)) {
            return $this->refused();
        }

        try {
            $requested = $join($member, $group, isset($validated['note']) ? Str::trim((string) $validated['note']) : null);
        } catch (GroupActionException $e) {
            return Response::error(match ($e->reason) {
                GroupActionFailure::AlreadyMember => 'You already belong to this group.',
                GroupActionFailure::AlreadyRequested => 'You have already asked to join; the admins have not decided yet.',
                GroupActionFailure::TooManyRequests => 'Too many requests. Try again in '.$e->retryAfter.' seconds.',
                default => 'You cannot join this group.',
            });
        }

        return Response::structured(['group' => GroupSummary::of($member, $group->refresh()), 'requested' => $requested]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)->required()->description('The group, as groupId from list-groups.'),
            'note' => $schema->string()->description('A word to the admins, for a group that needs approval.'),
        ];
    }
}

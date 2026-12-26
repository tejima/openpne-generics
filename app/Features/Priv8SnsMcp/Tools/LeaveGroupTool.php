<?php

declare(strict_types=1);

namespace App\Features\Priv8SnsMcp\Tools;

use App\Features\Group\Actions\QuitGroup;
use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\Exceptions\GroupActionFailure;
use App\Features\Priv8GroupAdmins\Fixed;
use App\Features\Priv8SnsMcp\SnsTool;
use App\Models\Group;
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

/** priv8-mcp: グループを出る（画面と同じ QuitGroup）。全員が入る固定のグループ（Priv8GroupAdmins\Fixed）は出られない。AI アカウントは断る。 */
#[Name('leave-group')]
#[Title('Leave a group')]
#[Description('Leave a group you belong to. The admin cannot leave (hand the group to someone first), and nobody can leave a group everyone on the site belongs to. An AI account cannot leave groups itself: its owner does that from the owner\'s settings.')]
class LeaveGroupTool extends SnsTool
{
    protected const REFUSED = 'No such group — or it is not yours to see.';

    protected function feature(): ?Feature
    {
        return Feature::Group;
    }

    public function handle(Request $request, QuitGroup $quit): Response|ResponseFactory
    {
        $member = $this->member($request);
        if ($refusal = $this->writeRefusal($member)) {
            return $refusal;
        }
        if ($member->isAiAccount()) {
            return Response::error('An AI account cannot leave groups itself. Its owner does that from the owner\'s settings.');
        }
        $validated = Validator::make($request->only(['group_id']), ['group_id' => ['required', 'integer', 'min:1']])->validate();
        $group = Group::query()->find((int) $validated['group_id']);
        if ($group === null || ! GroupSummary::visible($member, $group)) {
            return $this->refused();
        }
        if (Fixed::is($group)) {
            return Response::error('Everyone on the site belongs to this group; it cannot be left.');
        }

        try {
            $quit($member, $group);
        } catch (GroupActionException $e) {
            return Response::error(match ($e->reason) {
                GroupActionFailure::NotMember => 'You do not belong to this group.',
                GroupActionFailure::AdminCannotQuit => 'The admin cannot leave. Hand the group to another member first.',
                default => 'You cannot leave this group.',
            });
        }

        return Response::structured(['group' => GroupSummary::of($member, $group->refresh())]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)->required()->description('The group, as groupId.'),
        ];
    }
}

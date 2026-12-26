<?php

declare(strict_types=1);

namespace App\Features\Priv8House\Mcp;

use App\Features\GroupTalk\Actions\AddMessageReaction;
use App\Features\Priv8House\House;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Mcp\Tools\AddTalkReactionTool;
use App\Models\Member;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/** priv8: 居間の書き込みに絵文字を付ける。中身は上流の add-talk-reaction */
#[Name('react')]
#[Title('React with an emoji')]
#[Description('Put an emoji on something said in the living room, without saying anything.')]
#[IsDestructive(false)]
class ReactTool extends AddTalkReactionTool
{
    public function handle(Request $request, AddMessageReaction $add, ReactionAggregates $reactions): Response|ResponseFactory
    {
        $request->merge(['group_id' => House::groupId()]);

        /** @var Member $member */
        $member = $request->user();
        House::step($member);

        return parent::handle($request, $add, $reactions);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'message_id' => $schema->integer()->required()->description('The id of the message, from look-around.'),
            'emoji' => $this->emojiSchema($schema),
        ];
    }
}

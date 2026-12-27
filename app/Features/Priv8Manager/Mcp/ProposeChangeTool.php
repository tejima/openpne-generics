<?php

declare(strict_types=1);

namespace App\Features\Priv8Manager\Mcp;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\Priv8Manager\ManagerChanges;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8SecretRoom\SecretRooms;
use App\Mcp\McpAbilities;
use App\Mcp\Tools\TalkTool;
use App\Models\Group;
use App\Models\GroupMessage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * priv8: 会話の中の頼みを、AI が読んで「こう変えます」と出す（manager-ask、ManagerDesk::propose）。この道具では何も変わらない。
 * 変わるのは、その変更を画面でも自分でできる人がボタンを押したとき。
 */
#[Name('propose-change')]
#[Title('Propose a change to a group')]
#[Description('When a member asks for a change to a group (its name, description, icon, sidebar category, a scheduled time, or a new group), show in the talk exactly what would change, with buttons. This tool changes nothing itself: the change happens when someone who could make it on screen presses the button, and they can undo it afterwards. Give request_message_id, the message that asked. Only propose what that person asked for; deleting things and removing people are not possible here.')]
class ProposeChangeTool extends TalkTool
{
    protected function hasSomethingToOffer(): bool
    {
        return ManagerDesk::enabled();
    }

    public function handle(Request $request, ManagerDesk $desk): Response|ResponseFactory
    {
        $member = $this->member($request);
        if (! $member->tokenCan(McpAbilities::WRITE)) {
            return Response::error(self::MISSING_WRITE);
        }
        $data = Validator::make($request->all(), [
            'group_id' => ['required', 'integer', 'min:1'],
            'request_message_id' => ['required', 'integer', 'min:1'],
            'target_group_id' => ['nullable', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:500'],
            'changes' => ['required', 'array', 'min:1', 'max:6'],
            'changes.*.kind' => ['required', 'distinct', Rule::in(ManagerChanges::KINDS)],
            'changes.*.value' => ['required', 'string', 'max:2000'],
            'changes.*.starts_at' => ['required_if:changes.*.kind,event', 'nullable', 'date'],
            'changes.*.minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
        ])->validate();

        $group = Group::query()->find((int) $data['group_id']);
        $asked = $group === null ? null : GroupMessage::query()->where('group_id', $group->getKey())->with('author')->find((int) $data['request_message_id']);
        if ($group === null || $asked?->author === null || ! GroupTalkAccess::canPost($group, $member)) {
            return $this->refused();
        }
        if (ManagerRoom::enabled() && ! ManagerRoom::takes($group)) {
            return Response::error('Changes are taken only in the manager\'s room (group_id '.(ManagerRoom::id() ?? 'not made yet').'). Tell the person to ask there.');
        }
        $target = isset($data['target_group_id']) && (int) $data['target_group_id'] !== (int) $group->getKey() ? (int) $data['target_group_id'] : null;
        if ($target !== null && (Group::query()->whereKey($target)->doesntExist() || SecretRooms::closed($target))) {
            return $this->refused();
        }
        if ($asked->author->isAiAccount()) {
            return Response::error('Only a request written by a person can be proposed.');
        }
        try {
            $changes = array_map(fn (array $c): array => self::change($c) + ($target === null || $c['kind'] === 'create' ? [] : ['room' => $target]), array_values($data['changes']));
            $proposal = $desk->propose($member, $group, $asked->author, $changes, $asked, Str::trim((string) ($data['note'] ?? '')));
        } catch (ManagerRefused $e) {
            return Response::error($e->getMessage());
        }

        return Response::structured(['proposed' => ['messageId' => (int) $proposal->getKey(), 'changed' => false]]);
    }

    /**
     * AI の書いた 1 つの変更（kind・value・starts_at・minutes）を、ManagerChanges の形にする
     *
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     *
     * @throws ManagerRefused
     */
    public static function change(array $c): array
    {
        $checked = Validator::make($c, [
            'kind' => ['required', Rule::in(ManagerChanges::KINDS)],
            'value' => ['required', 'string', 'max:2000'],
            'starts_at' => ['required_if:kind,event', 'nullable', 'date'],
            'minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
        ]);
        if ($checked->fails()) {
            throw new ManagerRefused((string) $checked->errors()->first());
        }

        return ['kind' => $c['kind'], 'value' => Str::trim($c['value'])] + ($c['kind'] === 'event' ? ['at' => $c['starts_at'], 'minutes' => (int) ($c['minutes'] ?? 60)] : [])
            + ($c['kind'] === 'create' && ($c['secret'] ?? false) === true ? ['secret' => true] : []);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)->required()->description('The room the request was made in, and the group that changes unless target_group_id is given.'),
            'target_group_id' => $schema->integer()->min(1)->description('The group that changes, when it is not the room. Required for changes to a group asked for in the manager\'s room.'),
            'request_message_id' => $schema->integer()->min(1)->required()->description('The message that asked for it.'),
            'note' => $schema->string()->description('A short sentence shown above the change, in the language of the room.'),
            'changes' => $schema->array()->min(1)->max(6)->items($schema->object([
                'kind' => $schema->string()->enum(ManagerChanges::KINDS)->required()->description('name, description, icon (one emoji), category (of the sidebar, made if new), event (a scheduled time) or create (a new group; value is its name). Each kind once.'),
                'value' => $schema->string()->required()->description('The new value; for event, its title.'),
                'starts_at' => $schema->string()->description('event only: ISO 8601 with an offset.'),
                'minutes' => $schema->integer()->description('event only, default 60.'),
            ]))->required(),
        ];
    }
}

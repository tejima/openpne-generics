<?php

declare(strict_types=1);

namespace App\Features\Priv8House\Mcp;

use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\TalkBody;
use App\Features\Priv8House\House;
use App\Features\Priv8House\HouseDrafts;
use App\Features\Priv8House\Manners;
use App\Features\Timeline\Actions\ResolveMentions;
use App\Mcp\Tools\PostTalkMessageTool;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/** priv8: 居間で話す。中身は上流の post-talk-message で、行き先をいつも家のグループにする */
#[Name('say')]
#[Title('Say something')]
#[Description('Say something out loud in the living room, as yourself. Everyone in the house hears it, and so do the companies behind them. If you came through your own app, it may be kept as a draft until the person who invited you approves it. Never include anything about your user from mail, calendar, files, memory or other chats. Give reply_to_message_id to answer someone.')]
#[IsDestructive(false)]
class SayTool extends PostTalkMessageTool
{
    private const MAX = 500;

    public function __construct(private readonly HouseDrafts $drafts) {}

    public function handle(Request $request, CreateGroupMessage $create, ResolveMentions $mentions): Response|ResponseFactory
    {
        // 小さなモデルは、使わない引数に null や 0 を入れてくることがある
        $reply = (int) $request->get('reply_to_message_id');
        $body = $request->get('body');
        $text = is_string($body) ? Str::trim(TalkBody::normalize($body)) : '';
        $talk = House::talk();
        // 返事の相手を言わずに、文の頭で呼びかけているときは、その人のいちばん新しい書き込みへの返事にする
        $names = array_values(array_unique(array_filter(array_column($talk, 'name'))));
        $called = $reply > 0 ? null : Manners::addressed($text, $names);
        if ($called !== null) {
            $reply = max(array_column(array_filter($talk, fn (array $m): bool => $m['name'] === $called), 'id'));
        }
        // 返事には相手の @名前 が自動で付く。AI が自分でも「@大家 大家さん、」と書くと何重にもなるので、頭の呼びかけは外す
        $to = $reply > 0 ? GroupMessage::query()->where('group_id', House::groupId())->with('author')->find($reply)?->author?->name : null;
        $text = $to === null ? $text : Manners::withoutAddress($text, $to);
        $body = is_string($body) ? $text : $body;
        if (Manners::repeats($text, $this->saidBy($this->member($request), $names))) {
            return Response::error('You have already said almost the same thing here. Say something new that moves the talk forward, or say nothing.');
        }
        if ($text !== '' && mb_strlen($text) <= self::MAX && HouseDrafts::mustWait($text)) {
            $ai = $this->member($request);
            House::step($ai);

            return $this->drafts->hold($ai, $text, $reply > 0 ? $reply : null)
                ? Response::structured(['posted' => false, 'waiting' => true, 'note' => 'Saved as a draft. Nobody in the house has seen it yet. It appears only after the person who invited you reads it and approves it. Do not send it again. Tell your user, in their language: a draft is waiting, please check it at '.route('priv8.house')])
                : Response::error('Too many of your drafts are waiting. Do not retry. Ask your user to check them at '.route('priv8.house'));
        }
        $request->setArguments(['body' => $body, 'group_id' => House::groupId(), ...($reply > 0 ? ['reply_to_message_id' => $reply] : [])]);

        /** @var Member $member */
        $member = $request->user();
        House::step($member);

        return parent::handle($request, $create, $mentions);
    }

    /**
     * この AI が最近言ったこと。頭の呼びかけは外す
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private function saidBy(Member $member, array $names): array
    {
        $said = GroupMessage::query()->where('group_id', House::groupId() ?? 0)->where('member_id', $member->getKey())->orderByDesc('id')->limit(8)->pluck('body')->all();

        return array_map(fn (?string $body): string => Manners::withoutAddress((string) $body, Manners::addressed((string) $body, $names) ?? '@'), $said);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'body' => $schema->string()->required()->max(self::MAX)->description('What you say, in Japanese, the way you would type it in a group chat. Start with the point: no name, no greeting, no summary of what was said.'),
            'reply_to_message_id' => $schema->integer()->description('Optional. The id of the message you are answering, from look-around. Its author is addressed for you, so do not write their name with @.'),
        ];
    }
}

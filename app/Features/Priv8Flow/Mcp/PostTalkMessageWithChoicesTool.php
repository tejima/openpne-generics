<?php

declare(strict_types=1);

namespace App\Features\Priv8Flow\Mcp;

use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\TalkBody;
use App\Features\Priv8Flow\TalkChoices;
use App\Features\Timeline\Actions\ResolveMentions;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Mcp\Attributes\WritesOnce;
use App\Mcp\Tools\PostTalkMessageTool;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Support\MemberBudget;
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
 * priv8: 上流の post-talk-message に、選択肢のボタン（choices・choice_member_ids）を足したもの（priv8-flow-choices）。
 * 選択肢の無い呼び出しは上流とまったく同じ。App\Mcp\Servers\Priv8Tools が上流のものと差し替える。
 */
#[Name('post-talk-message')]
#[Title('Post a talk message')]
#[Description('Say something in a group talk room you belong to. The message is posted as you, is visible to the room immediately, and can be changed afterwards only with edit-post, where you have it. Answering a message by its id records the answer against it — the room sees which message you replied to — and addresses its author, who is then notified unless they chose no notifications for the room. To ask a question people answer with one tap, add choices: each becomes a button under the message; the first member to press one posts that choice\'s text as a reply to your message (you are notified), and the buttons close. read-talk-messages reports the choices and the answer.'.self::ONLY_AS_SHOWN)]
// 属性は親のクラスから引き継がれないので、上流の PostTalkMessageTool と同じものをここにも書く
#[Writes]
#[WritesOnce]
#[Spends(MemberBudget::Posting)]
class PostTalkMessageWithChoicesTool extends PostTalkMessageTool
{
    public function handle(Request $request, CreateGroupMessage $create, ResolveMentions $mentions): Response|ResponseFactory
    {
        if ($request->get('choices') === null) {
            return parent::handle($request, $create, $mentions);
        }

        $validated = Validator::make(
            ['choices' => $request->get('choices'), ...$request->only('choice_member_ids')],
            [
                'choices' => ['array', 'min:'.TalkChoices::MIN, 'max:'.TalkChoices::MAX],
                'choices.*' => ['required', 'string', 'distinct', 'max:'.TalkChoices::OPTION_MAX],
                'choice_member_ids' => ['sometimes', 'array', 'min:1'],
                'choice_member_ids.*' => ['integer', 'min:1'],
            ],
        )->validate();

        $options = array_values(array_map(fn (string $o) => Str::trim(TalkBody::normalize($o)), $validated['choices']));
        if (in_array('', $options, true) || count(array_unique($options)) !== count($options)) {
            return Response::error('Each choice needs its own non-blank text.');
        }

        $allowed = null;
        if (isset($validated['choice_member_ids'])) {
            $allowed = array_values(array_unique(array_map('intval', $validated['choice_member_ids'])));
            $members = GroupMember::query()->where('group_id', (int) $request->get('group_id'))->whereIn('member_id', $allowed)->count();
            if ($members !== count($allowed)) {
                return Response::error('choice_member_ids may only name members of this room.');
            }
        }

        $body = $request->get('body');
        $suffix = null;
        if (is_string($body)) {
            ['body' => $body, 'suffix' => $suffix] = TalkChoices::compose(Str::trim(TalkBody::normalize($body)), $options);
            $request->setArguments(['body' => $body] + $request->all());
        }

        // 選択肢はメッセージと同じトランザクションの中で付ける（TalkChoices::whilePosting、priv8-flow-choices-live）
        $response = TalkChoices::whilePosting(
            (int) $this->member($request)->getKey(),
            (int) $request->get('group_id'),
            $options,
            $allowed,
            $suffix,
            fn () => parent::handle($request, $create, $mentions),
        );
        $structured = $response instanceof ResponseFactory ? $response->getStructuredContent() : null;
        $id = $structured['message']['id'] ?? null;
        $message = is_int($id) ? GroupMessage::query()->find($id) : null;
        if ($message === null) {
            return $response;
        }

        if (TalkChoices::of($message) === null) {
            TalkChoices::attach($message, $options, $allowed, $suffix);
        }
        $structured['message'] += TalkChoices::forMcp($message);

        return Response::structured($structured);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return parent::schema($schema) + [
            'choices' => $schema->array()->items($schema->string()->max(TalkChoices::OPTION_MAX))->min(TalkChoices::MIN)->max(TalkChoices::MAX)
                ->description('Optional. '.TalkChoices::MIN.' to '.TalkChoices::MAX.' answers shown as buttons under the message, such as ["1. Saturday", "2. Sunday"] or ["Yes", "No"], each at most '.TalkChoices::OPTION_MAX.' characters. Pressing one posts its text as a reply to this message in the presser\'s name; only the first press counts. Any choice the body does not already spell out is appended to it as a line, so screens without buttons can still read them.'),
            'choice_member_ids' => $schema->array()->items($schema->integer()->min(1))
                ->description('Optional, with choices. Member ids (members of this room) who may press the buttons. Left out, every member of the room but you may.'),
        ];
    }
}

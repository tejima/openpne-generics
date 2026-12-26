<?php

namespace App\Features\Priv8Flow;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\Support\Collection;

/**
 * priv8: トークのメッセージに付ける選択肢のボタン（priv8-flow-choices、2026-12-23）。
 * AI（MCP の post-talk-message）が2〜5個の選択肢を付けて投稿し、読む人はボタンを押すだけで答える。
 * 押すと選択肢の文字を本文にした返信が押した人の名前で投稿され（AnswerTalkChoice）、ボタンは閉じる。
 * 上流のトークの画面にはボタンが無いので、選択肢が本文に書かれていなければ本文の末尾に書き足す（body_suffix）。
 */
class TalkChoices
{
    public const MIN = 2;

    public const MAX = 5;

    public const OPTION_MAX = 80;

    /** 一覧を出す前にまとめて読んだ分（message id => 行 or null）。読んだら外す */
    private static array $preloaded = [];

    /**
     * post-talk-message が投稿している間だけ置く、これから付ける選択肢（whilePosting）。
     *
     * @var array{member: int, group: int, options: list<string>, allowed: list<int>|null, suffix: string|null}|null
     */
    private static ?array $pending = null;

    /**
     * 本文に選択肢が全部書かれていなければ、末尾に1行ずつ書き足す。
     *
     * @param  list<string>  $options
     * @return array{body: string, suffix: string|null}
     */
    public static function compose(string $body, array $options): array
    {
        $missing = array_filter($options, fn (string $o) => ! str_contains($body, $o));
        if ($missing === []) {
            return ['body' => $body, 'suffix' => null];
        }
        $suffix = "\n\n".implode("\n", array_map(fn (string $o) => '・'.$o, $options));

        return ['body' => $body.$suffix, 'suffix' => $suffix];
    }

    /**
     * @param  list<string>  $options
     * @param  list<int>|null  $allowed
     */
    public static function attach(GroupMessage $message, array $options, ?array $allowed, ?string $suffix): TalkChoice
    {
        return TalkChoice::query()->create([
            'group_message_id' => $message->getKey(),
            'options' => array_values($options),
            'allowed_member_ids' => $allowed === null ? null : array_values(array_unique(array_map('intval', $allowed))),
            'body_suffix' => $suffix,
        ]);
    }

    /**
     * 投稿（$post）の間に作られた、その人・そのグループのメッセージに選択肢を付ける（priv8-flow-choices-live）。
     * 付けるのはメッセージの行を作った直後、同じトランザクションの中（attachPending、GroupMessage::created）。
     * 投稿が確定してから付けると、その間に Flow の新着の読み込みが入ったとき、選択肢の無いメッセージとして
     * 画面に入り、読み直すまでボタンにならなかった（ボタンの代わりに本文の末尾の「・選択肢」の行が見えた）。
     * 上流の CreateGroupMessage は別のトランザクションで包めない（PostImages::attach）ので、包む代わりにこうする。
     *
     * @template T
     *
     * @param  list<string>  $options
     * @param  list<int>|null  $allowed
     * @param  callable(): T  $post
     * @return T
     */
    public static function whilePosting(int $memberId, int $groupId, array $options, ?array $allowed, ?string $suffix, callable $post): mixed
    {
        self::$pending = ['member' => $memberId, 'group' => $groupId, 'options' => array_values($options), 'allowed' => $allowed, 'suffix' => $suffix];
        try {
            return $post();
        } finally {
            self::$pending = null;
        }
    }

    /** GroupMessage::created から呼ぶ（Priv8ServiceProvider）。whilePosting の間の最初の1件にだけ付ける */
    public static function attachPending(GroupMessage $message): void
    {
        $pending = self::$pending;
        if ($pending === null || (int) $message->member_id !== $pending['member'] || (int) $message->group_id !== $pending['group']) {
            return;
        }
        self::$pending = null;
        self::attach($message, $pending['options'], $pending['allowed'], $pending['suffix']);
    }

    /** @param  Collection<int, GroupMessage>  $messages */
    public static function preload(Collection $messages): void
    {
        $ids = $messages->map(fn (GroupMessage $m) => (int) $m->getKey())->all();
        if ($ids === []) {
            return;
        }
        $rows = TalkChoice::query()->with('answerer')->whereIn('group_message_id', $ids)->get()->keyBy('group_message_id');
        foreach ($ids as $id) {
            self::$preloaded[$id] = $rows->get($id);
        }
    }

    public static function of(GroupMessage $message): ?TalkChoice
    {
        $id = (int) $message->getKey();
        if (array_key_exists($id, self::$preloaded)) {
            $row = self::$preloaded[$id];
            unset(self::$preloaded[$id]);

            return $row;
        }

        return TalkChoice::query()->with('answerer')->where('group_message_id', $id)->first();
    }

    public static function canAnswer(?Member $member, TalkChoice $choice, GroupMessage $message, ?Group $group = null): bool
    {
        if ($member === null || $choice->isAnswered()) {
            return false;
        }
        $group ??= $message->group;
        if (! $group instanceof Group || ! GroupTalkAccess::canPost($group, $member)) {
            return false;
        }
        $allowed = $choice->allowed_member_ids;

        return $allowed === null
            ? (int) $message->member_id !== (int) $member->getKey()
            : in_array((int) $member->getKey(), array_map('intval', $allowed), true);
    }

    /**
     * Flow（上流のトークの JSON）に足す形。選択肢の無いメッセージには何も足さない（上流の形をそのままにする）。
     *
     * @return array{choices?: array{options: list<string>, allowed: list<int>|null, suffix: string|null, canAnswer: bool, answer: array{index: int, memberId: int|null, memberName: string|null, messageId: int|null}|null}}
     */
    public static function forWeb(GroupMessage $message, ?Member $viewer): array
    {
        $choice = self::of($message);

        return $choice === null ? [] : ['choices' => [
            'options' => $choice->options,
            'allowed' => $choice->allowed_member_ids,
            'suffix' => $choice->body_suffix,
            'canAnswer' => self::canAnswer($viewer, $choice, $message),
            'answer' => self::answer($choice),
        ]];
    }

    /**
     * MCP（read-talk-messages・post-talk-message）に足す形。選択肢の無いメッセージには何も足さない。
     *
     * @return array{choices?: array{options: list<string>, allowedMemberIds: list<int>|null, answer: array{index: int, option: string, memberId: int|null, memberName: string|null, messageId: int|null, answeredAt: string|null}|null}}
     */
    public static function forMcp(GroupMessage $message): array
    {
        $choice = self::of($message);
        if ($choice === null) {
            return [];
        }
        $answer = self::answer($choice);

        return ['choices' => [
            'options' => $choice->options,
            'allowedMemberIds' => $choice->allowed_member_ids,
            'answer' => $answer === null ? null : [
                'index' => $answer['index'],
                'option' => $choice->options[$answer['index']] ?? '',
                'memberId' => $answer['memberId'],
                'memberName' => $answer['memberName'],
                'messageId' => $answer['messageId'],
                'answeredAt' => $choice->answered_at?->toIso8601String(),
            ],
        ]];
    }

    /** forMcp() の形の宣言（上流の道具の outputSchema に足す）。選択肢の無いメッセージには付かない */
    public static function schema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'options' => $schema->array()->items($schema->string())->required(),
            'allowedMemberIds' => $schema->array()->items($schema->integer())->nullable()->required(),
            'answer' => $schema->object([
                'index' => $schema->integer()->required(),
                'option' => $schema->string()->required(),
                'memberId' => $schema->integer()->nullable()->required(),
                'memberName' => $schema->string()->nullable()->required(),
                'messageId' => $schema->integer()->nullable()->required(),
                'answeredAt' => $schema->string()->nullable()->required(),
            ])->nullable()->required(),
        ])->description('The buttons under the message, where it has any.');
    }

    /** @return array{index: int, memberId: int|null, memberName: string|null, messageId: int|null}|null */
    private static function answer(TalkChoice $choice): ?array
    {
        if (! $choice->isAnswered()) {
            return null;
        }

        return [
            'index' => (int) $choice->answer_index,
            'memberId' => $choice->answered_by === null ? null : (int) $choice->answered_by,
            'memberName' => $choice->answerer?->name,
            'messageId' => $choice->answer_message_id === null ? null : (int) $choice->answer_message_id,
        ];
    }
}

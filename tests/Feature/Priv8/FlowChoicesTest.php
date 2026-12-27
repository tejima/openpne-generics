<?php

namespace Tests\Feature\Priv8;

use App\Features\GroupTalk\Events\GroupMessagePosted;
use App\Features\Priv8Flow\Mcp\PostTalkMessageWithChoicesTool;
use App\Features\Priv8Flow\TalkChoice;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ReadTalkMessagesTool;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Mcp\TalkToolsTestCase;

/** priv8: Flow のメッセージに選択肢のボタン（priv8-flow-choices）。 */
class FlowChoicesTest extends TalkToolsTestCase
{
    public function test_an_ai_posts_choices_and_the_first_press_answers_with_a_reply(): void
    {
        Notification::fake();
        $group = $this->group();
        $bot = $this->joined($group, 'HQ bot');
        $hanako = $this->joined($group, '花子');
        $taro = $this->joined($group, '太郎');

        $this->acting($bot);
        OpenPneServer::tool(PostTalkMessageWithChoicesTool::class, [
            'group_id' => $group->getKey(),
            'body' => '集合はどちらにしますか？',
            'choices' => ['1. 土曜', '2. 日曜'],
        ])->assertOk()->assertStructuredContent(fn ($json) => $json
            ->where('message.body', "集合はどちらにしますか？\n\n・1. 土曜\n・2. 日曜")
            ->where('message.choices.options', ['1. 土曜', '2. 日曜'])
            ->where('message.choices.answer', null)
            ->etc());
        $question = GroupMessage::query()->where('member_id', $bot->getKey())->sole();

        // Flow（上流のトークの JSON）では、ボタンと、本文から外す書き足し
        $row = collect($this->web($hanako)->getJson("/groups/{$group->getKey()}/talk/messages")->assertOk()->json('messages'))->firstWhere('id', $question->getKey());
        $this->assertSame(['1. 土曜', '2. 日曜'], $row['choices']['options']);
        $this->assertSame("\n\n・1. 土曜\n・2. 日曜", $row['choices']['suffix']);
        $this->assertTrue($row['choices']['canAnswer']);

        // 問いを出した本人は押せない（既定）
        $this->web($bot)->postJson("/flow/{$group->getKey()}/choices/{$question->getKey()}", ['index' => 0])->assertStatus(409);

        $this->web($hanako)->postJson("/flow/{$group->getKey()}/choices/{$question->getKey()}", ['index' => 1])
            ->assertOk()->assertJsonPath('answered', true)->assertJsonPath('choices.answer.index', 1)->assertJsonPath('choices.canAnswer', false);
        $reply = GroupMessage::query()->where('member_id', $hanako->getKey())->sole();
        $this->assertSame('2. 日曜', $reply->body);
        $this->assertSame($question->getKey(), (int) $reply->in_reply_to_id);
        Notification::assertSentTo($bot, GroupTalkMentionedNotification::class, fn (GroupTalkMentionedNotification $n): bool => $n->isReply);

        // 決まったら閉じる。二人目は断られ、今の答えが返る
        $this->web($taro)->postJson("/flow/{$group->getKey()}/choices/{$question->getKey()}", ['index' => 0])
            ->assertStatus(409)->assertJsonPath('choices.answer.memberName', '花子');
        $this->assertSame(0, GroupMessage::query()->where('member_id', $taro->getKey())->count());

        // MCP で選択肢と答えが読める
        $this->acting($bot);
        OpenPneServer::tool(ReadTalkMessagesTool::class, ['group_id' => $group->getKey()])
            ->assertOk()->assertStructuredContent(fn ($json) => $json
            ->where('messages.0.choices.answer.option', '2. 日曜')
            ->where('messages.0.choices.answer.memberId', $hanako->getKey())
            ->where('messages.0.choices.answer.messageId', $reply->getKey())
            ->missing('messages.1.choices')
            ->etc());
    }

    public function test_only_the_named_members_may_press_and_a_body_that_spells_the_choices_is_kept(): void
    {
        $group = $this->group();
        $bot = $this->joined($group, 'HQ bot');
        $hanako = $this->joined($group, '花子');
        $taro = $this->joined($group, '太郎');
        $outsider = $this->joined($this->group(), '外の人');

        $this->acting($bot);
        // 部屋の外の人は指定できない
        OpenPneServer::tool(PostTalkMessageWithChoicesTool::class, [
            'group_id' => $group->getKey(), 'body' => '進めますか？ はい／いいえ', 'choices' => ['はい', 'いいえ'], 'choice_member_ids' => [$outsider->getKey()],
        ])->assertHasErrors();
        // 選択肢は2〜5個
        OpenPneServer::tool(PostTalkMessageWithChoicesTool::class, [
            'group_id' => $group->getKey(), 'body' => '進めますか？', 'choices' => ['はい'],
        ])->assertHasErrors();
        $this->assertSame(0, GroupMessage::query()->count());

        OpenPneServer::tool(PostTalkMessageWithChoicesTool::class, [
            'group_id' => $group->getKey(), 'body' => '進めますか？ はい／いいえ', 'choices' => ['はい', 'いいえ'], 'choice_member_ids' => [$taro->getKey()],
        ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('message.body', '進めますか？ はい／いいえ')->where('message.choices.allowedMemberIds', [$taro->getKey()])->etc());
        $question = GroupMessage::query()->sole();
        $this->assertNull(TalkChoice::query()->sole()->body_suffix);

        $this->web($hanako)->postJson("/flow/{$group->getKey()}/choices/{$question->getKey()}", ['index' => 0])->assertStatus(409)->assertJsonPath('choices.canAnswer', false);
        // 読める部屋（公開）でも、メンバーでなければ押せない
        $this->web($outsider)->postJson("/flow/{$group->getKey()}/choices/{$question->getKey()}", ['index' => 0])->assertStatus(409);
        $this->web($taro)->postJson("/flow/{$group->getKey()}/choices/{$question->getKey()}", ['index' => 5])->assertStatus(422);
        $this->web($taro)->postJson("/flow/{$group->getKey()}/choices/{$question->getKey()}", ['index' => 0])->assertOk();
        $this->assertSame('はい', GroupMessage::query()->where('member_id', $taro->getKey())->sole()->body);
    }

    public function test_a_post_without_choices_is_the_upstream_tool_unchanged(): void
    {
        $group = $this->group();
        $bot = $this->joined($group, 'HQ bot');
        $this->acting($bot);

        OpenPneServer::tool(PostTalkMessageWithChoicesTool::class, ['group_id' => $group->getKey(), 'body' => 'こんにちは'])
            ->assertOk()->assertStructuredContent(fn ($json) => $json->where('message.body', 'こんにちは')->missing('message.choices')->etc());
        $this->assertSame(0, TalkChoice::query()->count());
    }

    public function test_the_choices_are_there_as_soon_as_the_message_can_be_read(): void
    {
        // priv8-flow-choices-live: 投稿が確定した時点（GroupMessagePosted が届く時点）で、もう選択肢が付いている。
        // 確定してから付けていた頃は、その間に Flow の新着の読み込みが入るとボタンの無いメッセージとして画面に入った
        $group = $this->group();
        $bot = $this->joined($group, 'HQ bot');
        $hanako = $this->joined($group, '花子');
        $seen = [];
        Event::listen(GroupMessagePosted::class, function (GroupMessagePosted $event) use (&$seen, $hanako, $group): void {
            $row = collect($this->web($hanako)->getJson("/groups/{$group->getKey()}/talk/messages")->json('messages'))->firstWhere('id', $event->message->getKey());
            $seen[] = $row['choices']['canAnswer'] ?? null;
        });

        $this->acting($bot);
        OpenPneServer::tool(PostTalkMessageWithChoicesTool::class, [
            'group_id' => $group->getKey(),
            'body' => 'どちら？',
            'choices' => ['はい', 'いいえ'],
        ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('message.choices.options', ['はい', 'いいえ'])->etc());

        $this->assertSame([true], $seen);
        $this->assertSame(1, TalkChoice::query()->count());

        // 選択肢の無い投稿や、ほかの人の投稿には付かない
        $this->acting($bot);
        OpenPneServer::tool(PostTalkMessageWithChoicesTool::class, ['group_id' => $group->getKey(), 'body' => 'つぎ'])->assertOk();
        $this->assertSame([true, null], $seen);
        $this->assertSame(1, TalkChoice::query()->count());
    }

    /** MCP（Sanctum）で呼んだあとに、画面（web）の人として呼ぶ */
    private function web(Member $member): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        return $this->actingAs($member, 'web');
    }
}

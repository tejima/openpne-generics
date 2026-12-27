<?php

namespace Tests\Feature\Priv8;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: Flow の通知の仕上げ（priv8-flow-notify-more）。何も通知しない・メンションも Flow で開く・返信のメール */
class FlowNotifyLevelsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
    }

    /** @return array{0: Group, 1: Member, 2: Member} */
    private function room(): array
    {
        $group = Group::factory()->create();
        [$hanako, $taro] = Member::factory()->count(2)->create();
        foreach ([$hanako, $taro] as $m) {
            GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $m->id]);
        }

        return [$group, $hanako, $taro];
    }

    private function levelOf(Group $group, Member $member): ?string
    {
        return DB::table('group_members')->where('group_id', $group->id)->where('member_id', $member->id)->value('talk_notify_level');
    }

    private function mention(Group $group, Member $from, Member $to): void
    {
        $this->actingAs($from)->postJson("/groups/{$group->id}/talk", [
            'body' => "@{$to->name} 見て",
            'mentions' => [['member_id' => $to->id, 'offset' => 0, 'length' => mb_strlen("@{$to->name}")]],
        ])->assertCreated();
    }

    public function test_nothing_stops_mentions_and_replies_and_mentions_only_lets_them_through(): void
    {
        [$group, $hanako, $taro] = $this->room();
        $mine = GroupMessage::factory()->create(['group_id' => $group->id, 'member_id' => $hanako->id]);

        $this->actingAs($hanako)->postJson("/flow/{$group->id}/notify", ['level' => 'nothing'])->assertOk();
        $this->assertSame('none', $this->levelOf($group, $hanako));
        $this->actingAs($hanako)->get("/flow/{$group->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('silencedChannels', [$group->id])->where('mutedChannels', [$group->id]));

        $this->mention($group, $taro, $hanako);
        $this->actingAs($taro)->postJson("/groups/{$group->id}/talk", ['body' => 'それね', 'reply_to_message_id' => $mine->id])->assertCreated();
        $this->assertSame(0, $hanako->notifications()->count());

        // @メンションだけ に戻すと届く（ミュートは貫く）
        $this->actingAs($hanako)->postJson("/flow/{$group->id}/notify", ['level' => 'mentions'])->assertOk();
        $this->assertSame('mentions', $this->levelOf($group, $hanako));
        $this->mention($group, $taro, $hanako);
        $this->assertSame(1, $hanako->notifications()->count());

        // すべて に戻すとミュートも切れる
        $this->actingAs($hanako)->postJson("/flow/{$group->id}/notify", ['level' => 'all'])->assertOk();
        $this->assertNull($this->levelOf($group, $hanako));
        $this->actingAs($hanako)->postJson("/flow/{$group->id}/notify", ['level' => 'loud'])->assertStatus(422);
    }

    public function test_a_mention_notification_opens_the_message_in_flow(): void
    {
        [$group, $hanako, $taro] = $this->room();
        $message = GroupMessage::factory()->create(['group_id' => $group->id, 'member_id' => $taro->id]);
        $row = $hanako->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => GroupTalkMentionedNotification::class,
            'data' => (new GroupTalkMentionedNotification($taro, $message))->toArray($hanako),
        ]);

        $this->actingAs($hanako)->post("/notifications/{$row->id}/open")->assertRedirect("/flow/{$group->id}?m={$message->id}");
    }

    public function test_the_reply_mail_has_its_own_wording(): void
    {
        [$group, $hanako, $taro] = $this->room();
        $mine = GroupMessage::factory()->create(['group_id' => $group->id, 'member_id' => $hanako->id, 'body' => '土曜に集まりませんか']);
        $reply = GroupMessage::factory()->create(['group_id' => $group->id, 'member_id' => $taro->id, 'body' => '行きます！', 'in_reply_to_id' => $mine->id]);

        app()->setLocale('ja');
        $mail = GroupTalkMentionedNotification::ofReply($taro, $reply)->locale('ja')->toMail($hanako);
        $text = (string) $mail->render();

        $this->assertStringContainsString('さんからの返信', $mail->subject);
        $this->assertStringContainsString('土曜に集まりませんか', $text);
        $this->assertStringContainsString('行きます！', $text);
        $this->assertStringContainsString("/flow/{$group->id}?m={$reply->id}", $text);
        $this->assertStringNotContainsString('メンション', $text);
        $this->assertTrue($hanako->wantsNotification(NotificationKind::GroupTalkReply, NotificationChannel::Mail), '返信のメールは、初めから届く');
    }

    public function test_who_stopped_mentions_before_replies_had_a_setting_keeps_both_stopped(): void
    {
        [, $hanako, $taro] = $this->room();
        $hanako->setNotificationSetting(NotificationKind::GroupTalkMention, NotificationChannel::Mail, false);

        (require database_path('migrations/2027_01_16_000001_carry_the_reply_notice_choices_over.php'))->up();

        $this->assertFalse($hanako->fresh()->wantsNotification(NotificationKind::GroupTalkReply, NotificationChannel::Mail));
        $this->assertTrue($hanako->fresh()->wantsNotification(NotificationKind::GroupTalkReply, NotificationChannel::Web));
        $this->assertTrue($taro->fresh()->wantsNotification(NotificationKind::GroupTalkReply, NotificationChannel::Mail));
    }
}

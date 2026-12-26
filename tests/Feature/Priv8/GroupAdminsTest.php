<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Priv8GroupAdmins\GroupMentionNotification;
use App\Features\Priv8GroupAdmins\GroupMentions;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * priv8: 権限はグループとグループの管理者で表す（App\Features\Priv8GroupAdmins、2026-12-19）。
 * グループの管理者（管理者・副管理者）だけが、そのグループに一斉通知（@everyone・@グループ名）できる。
 * 全員が自動で入る固定のグループは、出入りできない。
 */
class GroupAdminsTest extends TestCase
{
    use RefreshDatabase;

    private Group $everyone;

    private Group $dbk;

    private Group $hq;

    protected function setUp(): void
    {
        parent::setUp();
        $this->everyone = Group::factory()->create(['name' => 'Everyone', 'is_default' => true]);
        $this->dbk = Group::factory()->create(['name' => 'DBK']);
        $this->hq = Group::factory()->create(['name' => 'Event HQ']);
    }

    /** @param array<int, GroupRole> $roles group id => role */
    private function member(array $roles = []): Member
    {
        $m = Member::factory()->create();
        foreach ([$this->everyone->id => GroupRole::Member] + $roles as $gid => $role) {
            GroupMember::factory()->create(['group_id' => $gid, 'member_id' => $m->id, 'role' => $role]);
        }

        return $m;
    }

    private function say(Member $author, Group $channel, string $body): void
    {
        $this->actingAs($author)->postJson("/groups/{$channel->id}/talk", ['body' => $body])->assertCreated();
    }

    public function test_the_targets_are_read_from_the_body(): void
    {
        $this->assertSame([$this->dbk->id], GroupMentions::targets('@everyone 集合', $this->dbk));
        $this->assertSame([$this->hq->id, $this->dbk->id], GroupMentions::targets('@event-hq と @DBK へ', $this->dbk));
        $this->assertSame([], GroupMentions::targets('mail@dbk と @dbkx と @everyones', $this->dbk));
    }

    public function test_a_plain_member_notifies_nobody(): void
    {
        Notification::fake();
        $author = $this->member([$this->dbk->id => GroupRole::Member]);
        $other = $this->member([$this->dbk->id => GroupRole::Member]);

        $this->say($author, $this->dbk, '@everyone 集合');

        Notification::assertNotSentTo($other, GroupMentionNotification::class);
    }

    public function test_an_admin_or_sub_admin_notifies_their_own_group_only(): void
    {
        Notification::fake();
        $sub = $this->member([$this->dbk->id => GroupRole::SubAdmin]);
        $dbk = $this->member([$this->dbk->id => GroupRole::Member]);
        $hq = $this->member([$this->hq->id => GroupRole::Member]);
        $someone = $this->member();

        $this->say($sub, $this->dbk, '@everyone 集合。@Event HQ にも @Everyone にも');

        Notification::assertSentTo($dbk, GroupMentionNotification::class);
        Notification::assertNotSentTo($hq, GroupMentionNotification::class);
        Notification::assertNotSentTo($someone, GroupMentionNotification::class);
        Notification::assertNotSentTo($sub, GroupMentionNotification::class);
    }

    public function test_an_admin_of_another_group_notifies_it_from_a_channel_its_members_can_read(): void
    {
        Notification::fake();
        $author = $this->member([$this->dbk->id => GroupRole::Member, $this->hq->id => GroupRole::Admin]);
        $hq = $this->member([$this->hq->id => GroupRole::Member]);

        // 読めないチャンネルの書き込みは、ほかのグループの人には届かない
        $this->dbk->forceFill(['topic_read_access' => TopicReadAccess::MembersOnly])->save();
        $this->say($author, $this->dbk, '@Event HQ へ');
        Notification::assertNotSentTo($hq, GroupMentionNotification::class);

        $this->dbk->forceFill(['topic_read_access' => TopicReadAccess::Everyone])->save();
        $this->say($author, $this->dbk, '@Event HQ へ');
        Notification::assertSentTo($hq, GroupMentionNotification::class);
    }

    public function test_the_feed_row_is_a_mention(): void
    {
        $admin = $this->member([$this->everyone->id => GroupRole::Admin]);
        GroupMember::query()->where('group_id', $this->everyone->id)->where('member_id', $admin->id)->update(['role' => GroupRole::Admin]);
        $someone = $this->member();

        $this->say($admin, $this->everyone, '@everyone お知らせです');

        $this->assertDatabaseHas('notifications', ['notifiable_id' => $someone->id, 'type' => GroupTalkMentionedNotification::class]);
    }

    /** 固定のグループ（全員が自動で入る）は、抜けることも外すこともできない。ほかのグループはこれまでどおり */
    public function test_nobody_leaves_or_is_dropped_from_a_fixed_group(): void
    {
        config(['openpne.surface_mode' => 'modern_only']);
        $owner = $this->member([$this->dbk->id => GroupRole::Member]);
        GroupMember::query()->where('group_id', $this->everyone->id)->where('member_id', $owner->id)->update(['role' => GroupRole::Admin]);
        $someone = $this->member([$this->dbk->id => GroupRole::Member]);

        $this->actingAs($someone)->post("/groups/{$this->everyone->id}/quit")->assertForbidden();
        $this->actingAs($owner)->post("/groups/{$this->everyone->id}/members/drop", ['member_id' => $someone->id])->assertForbidden();
        $this->assertDatabaseHas('group_members', ['group_id' => $this->everyone->id, 'member_id' => $someone->id]);

        $this->actingAs($someone)->get("/groups/{$this->everyone->id}")->assertInertia(fn ($p) => $p->where('canLeave', false)->etc());
        $this->actingAs($someone)->get("/groups/{$this->dbk->id}")->assertInertia(fn ($p) => $p->where('canLeave', true)->etc());

        $this->actingAs($someone)->post("/groups/{$this->dbk->id}/quit")->assertRedirect();
        $this->assertDatabaseMissing('group_members', ['group_id' => $this->dbk->id, 'member_id' => $someone->id]);
    }
}

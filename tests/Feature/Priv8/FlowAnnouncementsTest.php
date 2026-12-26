<?php

namespace Tests\Feature\Priv8;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Priv8Flow\FlowAnnouncement;
use App\Features\Priv8Flow\FlowAnnouncementNotice;
use App\Features\Priv8Flow\FlowAnnouncements;
use App\Features\Priv8Notify\Priv8NotificationRows;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * priv8: Flow のお知らせ（@everyone、flow-announcements-proto）。設定 PRIV8_FLOW_ANNOUNCEMENTS がオンのときだけ。
 */
class FlowAnnouncementsTest extends TestCase
{
    use RefreshDatabase;

    private Group $everyone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->everyone = Group::factory()->create(['name' => '全員']);
        config(['priv8.flow_announcements' => true, 'priv8.flow_announcements_group' => $this->everyone->id]);
    }

    /** @return array{Group, Member, Member, Member} 小さなグループ・サイトの管理者・グループのメンバー・入っていない人 */
    private function room(): array
    {
        $group = Group::factory()->create(['name' => 'organizer', 'topic_read_access' => TopicReadAccess::MembersOnly]);
        $admin = Member::factory()->administrator()->create();
        [$member, $outsider] = Member::factory()->count(2)->create();
        GroupMember::factory()->admin()->create(['group_id' => $group->id, 'member_id' => $admin->id]);
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $member->id]);
        foreach ([$admin, $member, $outsider] as $m) {
            GroupMember::factory()->create(['group_id' => $this->everyone->id, 'member_id' => $m->id]);
        }

        return [$group, $admin, $member, $outsider];
    }

    private function say(Group $group, Member $author, string $body = "@everyone 明日の集合は10時です\n駅の北口で"): GroupMessage
    {
        return GroupMessage::query()->create(['group_id' => $group->id, 'member_id' => $author->id, 'body' => $body]);
    }

    /** @return list<string> */
    private function announcementNotices(Member $member): array
    {
        return $member->notifications()->get()->filter(fn ($n) => ($n->data['type'] ?? null) === FlowAnnouncementNotice::FLOW_ANNOUNCEMENT)->map(fn ($n) => (string) $n->data['title'])->values()->all();
    }

    public function test_an_admin_announces_to_everyone_and_it_is_copied_for_those_outside_the_group(): void
    {
        [$group, $admin, $member, $outsider] = $this->room();
        $ai = Member::factory()->aiAccount($admin)->create();
        $message = $this->say($group, $admin);

        $this->actingAs($admin)->postJson("/flow/{$group->id}/announcements", ['message_id' => $message->id])->assertCreated();

        $announcement = FlowAnnouncement::query()->sole();
        $this->assertSame('明日の集合は10時です', $announcement->title);
        $copy = GroupMessage::query()->findOrFail($announcement->copy_message_id);
        $this->assertSame($this->everyone->id, (int) $copy->group_id);
        $this->assertSame($message->body, $copy->body);

        // サイトの全員（グループに入っていない人・AI も）に届き、書いた人には届かない
        foreach ([$member, $outsider, $ai] as $m) {
            $this->assertSame(['明日の集合は10時です'], $this->announcementNotices($m));
        }
        $this->assertSame([], $this->announcementNotices($admin));
        $this->assertSame(3, $announcement->recipients);

        // 通知の一覧の文面と、押すと写しを開く
        $row = $outsider->notifications()->sole();
        $this->actingAs($outsider)->post("/notifications/{$row->id}/open")->assertRedirect("/flow/{$this->everyone->id}?m={$copy->id}");
        app()->setLocale('ja');
        $this->assertSame("📢 {$admin->name}さんのお知らせ: 明日の集合は10時です", Priv8NotificationRows::label($row->data, $admin->name));
        app()->setLocale('en');
    }

    public function test_it_stays_in_the_band_until_read(): void
    {
        [$group, $admin, $member, $outsider] = $this->room();
        $this->actingAs($admin)->postJson("/flow/{$group->id}/announcements", ['message_id' => $this->say($group, $admin)->id])->assertCreated();
        $announcement = FlowAnnouncement::query()->sole();

        $state = $this->actingAs($outsider)->getJson('/flow/announcements')->assertOk();
        $state->assertJsonPath('unread.0.title', '明日の集合は10時です')
            ->assertJsonPath('unread.0.origin', 'organizer')
            ->assertJsonPath('unread.0.url', "/flow/{$this->everyone->id}?m={$announcement->copy_message_id}")
            ->assertJsonPath('canAnnounce', false)
            ->assertJsonPath('quota', null)
            ->assertJsonPath("messages.{$announcement->copy_message_id}.copy", true);
        // 書いた人の帯には出ない。管理者には読んだ人の数（書いた人を含む）
        $this->actingAs($admin)->getJson('/flow/announcements')
            ->assertJsonPath('unread', [])
            ->assertJsonPath("messages.{$announcement->message_id}.reads", 1)
            ->assertJsonPath("messages.{$announcement->message_id}.recipients", 3);

        // 帯から読む
        $this->actingAs($outsider)->postJson("/flow/announcements/{$announcement->id}/read")->assertOk()->assertJsonPath('unread', []);
        // 通知のリンク（?m=）で開いても読んだことになる
        $this->actingAs($member)->get("/flow/{$this->everyone->id}?m={$announcement->copy_message_id}")->assertOk();
        $this->actingAs($member)->getJson('/flow/announcements')->assertJsonPath('unread', []);
    }

    public function test_only_site_admins_can_announce_and_only_their_own_fresh_message(): void
    {
        [$group, $admin, $member] = $this->room();

        $this->actingAs($member)->postJson("/flow/{$group->id}/announcements", ['message_id' => $this->say($group, $member)->id])->assertForbidden();
        // ほかの人の書き込みはお知らせにできない
        $this->actingAs($admin)->postJson("/flow/{$group->id}/announcements", ['message_id' => $this->say($group, $member)->id])->assertForbidden();

        // 書いてから時間がたったものはできない
        $old = $this->say($group, $admin);
        $this->travel(FlowAnnouncements::GRACE_MINUTES + 1)->minutes();
        $this->actingAs($admin)->postJson("/flow/{$group->id}/announcements", ['message_id' => $old->id])->assertStatus(422)->assertJsonPath('error', 'too-old');

        // 同じ書き込みは二度できない
        $fresh = $this->say($group, $admin);
        $this->actingAs($admin)->postJson("/flow/{$group->id}/announcements", ['message_id' => $fresh->id])->assertCreated();
        $this->actingAs($admin)->postJson("/flow/{$group->id}/announcements", ['message_id' => $fresh->id])->assertStatus(422)->assertJsonPath('error', 'already');
        $this->assertSame(1, FlowAnnouncement::query()->count());
    }

    public function test_an_ordinary_post_with_everyone_sends_no_announcement(): void
    {
        [$group, $admin, $member, $outsider] = $this->room();
        $this->actingAs($member)->postJson("/groups/{$group->id}/talk", ['body' => '@everyone みんな見て'])->assertCreated();

        $this->assertSame(0, FlowAnnouncement::query()->count());
        $this->assertSame([], $this->announcementNotices($outsider));
        $this->assertSame([], $this->announcementNotices($admin));
    }

    public function test_the_limit_counts_the_whole_site_by_japanese_day_and_month(): void
    {
        [$group, $admin] = $this->room();
        $other = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $other->id, 'member_id' => $admin->id]);
        config(['priv8.flow_announcements_daily' => 2, 'priv8.flow_announcements_monthly' => 3]);
        // 日本時間 12/1 の 23:50（UTC では 14:50）
        $this->travelTo(CarbonImmutable::parse('2026-12-01 23:50:00', 'Asia/Tokyo'));

        $this->actingAs($admin)->postJson("/flow/{$group->id}/announcements", ['message_id' => $this->say($group, $admin)->id])->assertCreated();
        $this->actingAs($admin)->postJson("/flow/{$other->id}/announcements", ['message_id' => $this->say($other, $admin)->id])->assertCreated();
        // 3回目はその日の上限（ふつうの書き込みとしては残る）
        $third = $this->say($group, $admin);
        $this->actingAs($admin)->postJson("/flow/{$group->id}/announcements", ['message_id' => $third->id])
            ->assertStatus(422)->assertJsonPath('error', 'limit')->assertJsonPath('quota.todayLeft', 0)->assertJsonPath('quota.monthLeft', 1);
        $this->assertNotNull(GroupMessage::query()->find($third->id));

        // 日本時間の日が変われば、その日の分は戻る。月の上限は残る
        $this->travelTo(CarbonImmutable::parse('2026-12-02 00:05:00', 'Asia/Tokyo'));
        $this->actingAs($admin)->getJson('/flow/announcements')->assertJsonPath('quota.todayLeft', 2)->assertJsonPath('quota.monthLeft', 1);
        $this->actingAs($admin)->postJson("/flow/{$group->id}/announcements", ['message_id' => $this->say($group, $admin)->id])->assertCreated();
        $this->actingAs($admin)->postJson("/flow/{$group->id}/announcements", ['message_id' => $this->say($group, $admin)->id])
            ->assertStatus(422)->assertJsonPath('quota.monthLeft', 0);
    }

    public function test_the_mail_is_a_full_receipt_with_fixed_headers_and_one_click_unsubscribe(): void
    {
        [$group, $admin, $member] = $this->room();
        $this->actingAs($admin)->postJson("/flow/{$group->id}/announcements", ['message_id' => $this->say($group, $admin)->id])->assertCreated();
        $notice = new FlowAnnouncementNotice(FlowAnnouncement::query()->sole());

        $this->assertSame(['database', 'mail'], $notice->via($member));
        $mail = $notice->toMail($member);
        $this->assertStringStartsWith('['.sns_name().' お知らせ] 明日の集合は10時です', $mail->subject);
        $body = (string) view('mail.template-text', $mail->viewData)->render();
        $this->assertStringContainsString('駅の北口で', $body);
        $this->assertStringContainsString('#organizer', $body);

        $email = new Email;
        foreach ($mail->callbacks as $callback) {
            $callback($email);
        }
        $headers = $email->getHeaders();
        $this->assertStringStartsWith('announcements <announcements.', $headers->get('List-Id')?->getBodyAsString() ?? '');
        $this->assertSame('List-Unsubscribe=One-Click', $headers->get('List-Unsubscribe-Post')?->getBodyAsString());
        $unsubscribe = trim($headers->get('List-Unsubscribe')?->getBodyAsString() ?? '', '<>');

        // 署名の無い URL は断る。GET は確かめるだけ、POST（ワンクリック）で止まる
        $this->post("/flow/announcements/unsubscribe/{$member->id}")->assertForbidden();
        $this->get($unsubscribe)->assertOk();
        $this->assertTrue(FlowAnnouncements::wantsMail($member));
        $this->post($unsubscribe)->assertOk();
        $this->assertFalse(FlowAnnouncements::wantsMail($member));
        $this->assertSame(['database'], $notice->via($member));

        // 画面から戻せる
        $this->actingAs($member)->postJson('/flow/announcements/mail', ['enabled' => true])->assertOk();
        $this->assertTrue(FlowAnnouncements::wantsMail($member));
        $this->actingAs($member)->get('/flow/announcements/mail')->assertOk();
        $this->actingAs($member)->get('/flow/announcements/mailFilters.xml')->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="mailFilters.xml"');
    }

    public function test_when_the_setting_is_off_nothing_is_offered(): void
    {
        [$group, $admin] = $this->room();
        config(['priv8.flow_announcements' => false]);
        $message = $this->say($group, $admin);

        $this->actingAs($admin)->getJson('/flow/announcements')->assertNotFound();
        $this->actingAs($admin)->postJson("/flow/{$group->id}/announcements", ['message_id' => $message->id])->assertNotFound();
        $this->actingAs($admin)->get('/flow/announcements/mail')->assertNotFound();
        $this->actingAs($admin)->get("/flow/{$group->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('announcements', false));
        $this->assertSame(0, FlowAnnouncement::query()->count());
    }

    public function test_when_the_setting_is_on_the_flow_page_says_so(): void
    {
        [$group, $admin] = $this->room();
        $this->actingAs($admin)->get("/flow/{$group->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('announcements', true));
    }
}

<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormResponse;
use App\Features\Priv8Notify\Priv8Notice;
use App\Features\Priv8Notify\Priv8NotificationRows;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** priv8: アンケートを SNS の通知で知らせる（form-sns-notify、App\Features\Priv8Forms\FormNotices） */
class FormsNotifyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.forms' => true]);
    }

    private function draft(Member $owner, array $over = []): Form
    {
        return Form::query()->create($over + [
            'owner_id' => $owner->getKey(),
            'scope' => Form::SCOPE_MEMBERS,
            'title' => '忘年会の日程',
            'questions' => [['id' => 'day', 'type' => 'choice', 'title' => 'いつ', 'description' => '', 'required' => true, 'options' => ['金', '土'], 'other' => false]],
            'status' => Form::STATUS_DRAFT,
        ]);
    }

    private function join(Member $member, Group $group): void
    {
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
    }

    /** @return list<string> */
    private function types(Member $member): array
    {
        return $member->notifications()->get()->map(fn ($n) => $n->data['type'] ?? '')->all();
    }

    public function test_publishing_to_a_group_notifies_only_that_group_once_and_opens_the_form(): void
    {
        $group = Group::factory()->create();
        [$owner, $hanako, $taro] = Member::factory()->count(3)->create();
        $ai = Member::factory()->aiAccount($owner)->create();
        foreach ([$owner, $hanako, $ai] as $m) {
            $this->join($m, $group);
        }
        $form = $this->draft($owner, ['scope' => Form::SCOPE_GROUP, 'group_id' => $group->id]);

        $this->actingAs($owner)->post("/forms/{$form->id}/status", ['status' => 'open'])->assertRedirect();

        $this->assertSame([Priv8Notice::FORM_PUBLISHED], $this->types($hanako));
        $this->assertSame([], $this->types($taro));
        $this->assertSame([], $this->types($owner));
        $this->assertSame([], $this->types($ai));

        // 通知の一覧の文面と、押すと開く先
        $row = $hanako->notifications()->sole();
        $this->assertSame('priv8_notice', $row->data['kind']);
        $this->actingAs($hanako)->post("/notifications/{$row->id}/open")->assertRedirect("/forms/{$form->id}");
        app()->setLocale('ja');
        $this->assertSame("{$owner->name}さんからアンケート「忘年会の日程」が届きました。", Priv8NotificationRows::label($row->data, $owner->name));
        $this->assertSame('アンケート「忘年会の日程」に新しい回答が3件届きました', Priv8NotificationRows::label(['kind' => 'priv8_notice', 'type' => Priv8Notice::FORM_RESPONSES, 'title' => '忘年会の日程', 'count' => 3], null));
        app()->setLocale('en');

        // 止めて始め直しても、もう送らない
        $this->actingAs($owner)->post("/forms/{$form->id}/status", ['status' => 'closed']);
        $this->actingAs($owner)->post("/forms/{$form->id}/status", ['status' => 'open']);
        $this->assertCount(1, $hanako->notifications()->get());
    }

    public function test_a_reminder_goes_once_to_those_who_have_not_answered_the_day_before_it_closes(): void
    {
        [$owner, $hanako, $taro] = Member::factory()->count(3)->create();
        $form = $this->draft($owner, ['status' => Form::STATUS_OPEN, 'closes_at' => now()->addHours(30), 'published_notified_at' => now()->subDays(3)]);
        FormResponse::query()->create(['form_id' => $form->id, 'member_id' => $taro->id, 'answers' => ['day' => '金']]);

        // まだ 24 時間より前
        $this->artisan('priv8:forms-notify')->assertSuccessful();
        $this->assertSame([], $this->types($hanako));

        $this->travel(7)->hours();
        $this->artisan('priv8:forms-notify')->assertSuccessful();
        $this->artisan('priv8:forms-notify')->assertSuccessful();
        $this->assertSame([Priv8Notice::FORM_REMINDER], $this->types($hanako));
        $this->assertNotContains(Priv8Notice::FORM_REMINDER, $this->types($taro));
        $this->assertNotContains(Priv8Notice::FORM_REMINDER, $this->types($owner));
    }

    public function test_a_form_published_just_before_it_closes_gets_no_reminder(): void
    {
        [$owner, $hanako] = Member::factory()->count(2)->create();
        $form = $this->draft($owner, ['closes_at' => now()->addHours(10)]);
        $this->actingAs($owner)->post("/forms/{$form->id}/status", ['status' => 'open']);

        $this->artisan('priv8:forms-notify')->assertSuccessful();
        $this->assertSame([Priv8Notice::FORM_PUBLISHED], $this->types($hanako));
    }

    public function test_the_owner_gets_responses_in_one_digest_per_run(): void
    {
        [$owner, $hanako, $taro] = Member::factory()->count(3)->create();
        $form = $this->draft($owner);
        $this->actingAs($owner)->post("/forms/{$form->id}/status", ['status' => 'open']);

        $this->travel(1)->minutes();
        $this->actingAs($hanako)->post("/forms/{$form->id}/respond", ['answers' => ['day' => '金']]);
        $this->actingAs($taro)->post("/forms/{$form->id}/respond", ['answers' => ['day' => '土']]);
        $this->assertSame(2, FormResponse::query()->count());

        $this->travel(1)->minutes();
        $this->artisan('priv8:forms-notify')->assertSuccessful();
        $row = $owner->notifications()->sole();
        $this->assertSame(Priv8Notice::FORM_RESPONSES, $row->data['type']);
        $this->assertSame(2, $row->data['count']);
        $this->assertNull($row->data['author_id']);
        $this->actingAs($owner)->post("/notifications/{$row->id}/open")->assertRedirect("/forms/{$form->id}/edit?tab=responses");

        // 新しい回答が無ければ、次は送らない
        $this->travel(1)->hours();
        $this->artisan('priv8:forms-notify')->assertSuccessful();
        $this->assertCount(1, $owner->notifications()->get());
    }
}

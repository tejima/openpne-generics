<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormResponse;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: 貼ったアンケートのリンクのカードと、グループのページの「このグループのアンケート」（form-sns-card） */
class FormsCardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.forms' => true]);
    }

    private function form(Member $owner, array $over = []): Form
    {
        return Form::query()->create($over + [
            'owner_id' => $owner->getKey(),
            'scope' => Form::SCOPE_MEMBERS,
            'title' => '持ち物アンケート',
            'questions' => [['id' => 'a', 'type' => 'short', 'title' => '持ち物', 'description' => '', 'required' => true]],
            'status' => Form::STATUS_OPEN,
        ]);
    }

    private function join(Member $member, Group $group): void
    {
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
    }

    public function test_the_card_shows_title_deadline_count_and_whether_the_viewer_answered(): void
    {
        [$owner, $hanako, $taro] = Member::factory()->count(3)->create();
        $form = $this->form($owner, ['closes_at' => now()->addDays(2)]);
        FormResponse::query()->create(['form_id' => $form->id, 'member_id' => $taro->id, 'answers' => ['a' => '工具']]);

        $this->actingAs($hanako)->getJson("/forms/{$form->id}/card")->assertOk()
            ->assertJsonPath('card.title', '持ち物アンケート')
            ->assertJsonPath('card.status', 'open')
            ->assertJsonPath('card.responses', 1)
            ->assertJsonPath('card.answered', false)
            ->assertJsonPath('card.canAnswer', true)
            ->assertJsonPath('card.mine', false);
        $this->assertNotNull($this->actingAs($hanako)->getJson("/forms/{$form->id}/card")->json('card.closesAt'));

        $this->actingAs($taro)->getJson("/forms/{$form->id}/card")->assertJsonPath('card.answered', true);
        $form->update(['allow_edit' => false]);
        $this->actingAs($taro)->getJson("/forms/{$form->id}/card")->assertJsonPath('card.canAnswer', false);
        $this->actingAs($owner)->getJson("/forms/{$form->id}/card")->assertJsonPath('card.mine', true);
    }

    public function test_those_outside_the_audience_and_drafts_get_nothing(): void
    {
        $group = Group::factory()->create();
        [$owner, $outsider] = Member::factory()->count(2)->create();
        $this->join($owner, $group);
        $form = $this->form($owner, ['scope' => Form::SCOPE_GROUP, 'group_id' => $group->id]);
        $draft = $this->form($owner, ['status' => Form::STATUS_DRAFT]);

        $this->actingAs($outsider)->getJson("/forms/{$form->id}/card")->assertNotFound();
        $this->actingAs($outsider)->getJson("/forms/{$draft->id}/card")->assertNotFound();
        $this->actingAs($outsider)->getJson('/forms/999999/card')->assertNotFound();
        $this->actingAs($owner)->getJson("/forms/{$draft->id}/card")->assertOk()->assertJsonPath('card.status', 'draft');

        config(['priv8.forms' => false]);
        $this->actingAs($owner)->getJson("/forms/{$form->id}/card")->assertNotFound();
    }

    public function test_the_group_page_lists_its_forms_with_open_ones_first(): void
    {
        config(['openpne.surface_mode' => 'modern_default', 'priv8.basic_pages' => true]);
        $group = Group::factory()->create();
        [$owner, $hanako, $outsider] = Member::factory()->count(3)->create();
        $this->join($owner, $group);
        $this->join($hanako, $group);
        $closed = $this->form($owner, ['scope' => Form::SCOPE_GROUP, 'group_id' => $group->id, 'title' => '終わった', 'status' => Form::STATUS_CLOSED]);
        $this->travel(1)->minutes();
        $closed->touch();
        $this->form($owner, ['scope' => Form::SCOPE_GROUP, 'group_id' => $group->id, 'title' => '受付中']);
        $this->form($owner, ['scope' => Form::SCOPE_GROUP, 'group_id' => $group->id, 'title' => '下書き', 'status' => Form::STATUS_DRAFT]);
        $this->form($owner, ['title' => '全員向け']);

        $this->actingAs($hanako)->get("/groups/{$group->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('priv8Page.forms.total', 2)
            ->where('priv8Page.forms.forms.0.title', '受付中')
            ->where('priv8Page.forms.forms.1.title', '終わった'));

        // 参加していない人には出さない（公開のグループでも、アンケートはグループの中のもの）
        $this->actingAs($outsider)->get("/groups/{$group->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('priv8Page.forms', null));
    }
}

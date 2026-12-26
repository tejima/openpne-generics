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

/** priv8: アンケート（App\Features\Priv8Forms、/forms）。 */
class FormsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['priv8.forms' => true]);
    }

    /** @return list<array<string, mixed>> */
    private function questions(): array
    {
        return [
            ['id' => 'name', 'type' => 'short', 'title' => 'お名前', 'description' => '', 'required' => true],
            ['id' => 'color', 'type' => 'choice', 'title' => '好きな色', 'description' => '', 'required' => true, 'options' => ['赤', '青'], 'other' => true],
            ['id' => 'days', 'type' => 'checkbox', 'title' => '来られる日', 'description' => '', 'required' => false, 'options' => ['土', '日'], 'other' => false],
            ['id' => 'sec', 'type' => 'section', 'title' => '最後に', 'description' => '', 'required' => false],
            ['id' => 'score', 'type' => 'scale', 'title' => '満足度', 'description' => '', 'required' => false, 'min' => 1, 'max' => 5, 'minLabel' => '低い', 'maxLabel' => '高い'],
        ];
    }

    private function form(Member $owner, array $over = []): Form
    {
        return Form::query()->create($over + [
            'owner_id' => $owner->getKey(),
            'scope' => Form::SCOPE_MEMBERS,
            'title' => '集まりのアンケート',
            'questions' => $this->questions(),
            'status' => Form::STATUS_OPEN,
        ]);
    }

    private function join(Member $member, Group $group): void
    {
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
    }

    public function test_a_guest_is_sent_to_the_login_and_the_switch_off_answers_404(): void
    {
        $this->get('/forms')->assertRedirect();
        config(['priv8.forms' => false]);
        $this->actingAs(Member::factory()->create())->get('/forms')->assertNotFound();
    }

    public function test_creating_makes_a_draft_and_opens_the_editor(): void
    {
        $owner = Member::factory()->create();

        $response = $this->actingAs($owner)->post('/forms/create');

        $form = Form::query()->sole();
        $response->assertRedirect("/forms/{$form->id}/edit");
        $this->assertSame(Form::STATUS_DRAFT, $form->status);
        $this->actingAs($owner)->get("/forms/{$form->id}/edit")
            ->assertInertia(fn (AssertableInertia $page) => $page->component('forms/edit')->where('form.id', $form->id)->where('tab', 'questions'));
    }

    public function test_a_draft_is_hidden_from_others_and_only_the_owner_edits(): void
    {
        $owner = Member::factory()->create();
        $other = Member::factory()->create();
        $form = $this->form($owner, ['status' => Form::STATUS_DRAFT]);

        $this->actingAs($other)->get("/forms/{$form->id}")->assertNotFound();
        $this->actingAs($owner)->get("/forms/{$form->id}")->assertOk();

        $form->update(['status' => Form::STATUS_OPEN]);
        $this->actingAs($other)->get("/forms/{$form->id}")->assertOk();
        $this->actingAs($other)->get("/forms/{$form->id}/edit")->assertNotFound();
        $this->actingAs($other)->postJson("/forms/{$form->id}/save", ['version' => 1, 'content' => '{}'])->assertNotFound();
        $this->actingAs($other)->post("/forms/{$form->id}/delete")->assertNotFound();
        $this->actingAs($other)->get("/forms/{$form->id}/results.csv")->assertNotFound();
    }

    public function test_saving_normalizes_questions_and_checks_the_version(): void
    {
        $owner = Member::factory()->create();
        $form = $this->form($owner, ['status' => Form::STATUS_DRAFT, 'questions' => []]);
        $state = [
            'title' => ' 新しい題 ',
            'description' => '説明',
            'scope' => 'members',
            'groupId' => null,
            'anonymous' => true,
            'allowEdit' => false,
            'showSummary' => true,
            'closesAt' => null,
            'questions' => [
                ['id' => 'a', 'type' => 'dropdown', 'title' => 'どれ', 'description' => '', 'required' => true, 'options' => ['x', '', 'x', 'y'], 'other' => true],
                ['id' => 'b', 'type' => 'scale', 'title' => '目盛り', 'description' => '', 'required' => false, 'min' => 3, 'max' => 99],
            ],
        ];

        $this->actingAs($owner)->postJson("/forms/{$form->id}/save", ['version' => 1, 'content' => json_encode($state)])
            ->assertOk()->assertJson(['version' => 2]);

        $form->refresh();
        $this->assertSame('新しい題', $form->title);
        $this->assertTrue($form->anonymous);
        $this->assertFalse($form->allow_edit);
        $this->assertSame(['x', 'y'], $form->questions[0]['options']);
        $this->assertFalse($form->questions[0]['other']);
        $this->assertSame([1, 10], [$form->questions[1]['min'], $form->questions[1]['max']]);

        // 古い version からの保存は 409 で、いまの中身を返す
        $this->actingAs($owner)->postJson("/forms/{$form->id}/save", ['version' => 1, 'content' => json_encode($state)])
            ->assertStatus(409)->assertJsonPath('form.title', '新しい題');

        // 重なった ID・知らない種類は受け付けない
        $bad = $state;
        $bad['questions'][1]['id'] = 'a';
        $this->actingAs($owner)->postJson("/forms/{$form->id}/save", ['version' => 2, 'content' => json_encode($bad)])->assertStatus(422);
    }

    public function test_a_group_form_is_only_for_that_groups_members(): void
    {
        $owner = Member::factory()->create();
        $inside = Member::factory()->create();
        $outside = Member::factory()->create();
        $group = Group::factory()->create();
        $this->join($owner, $group);
        $this->join($inside, $group);
        $form = $this->form($owner, ['scope' => Form::SCOPE_GROUP, 'group_id' => $group->getKey()]);

        $this->actingAs($outside)->get("/forms/{$form->id}")->assertNotFound();
        $this->actingAs($outside)->post("/forms/{$form->id}/respond", ['answers' => ['name' => 'x', 'color' => '赤']])->assertNotFound();
        $this->actingAs($inside)->get('/forms')
            ->assertInertia(fn (AssertableInertia $page) => $page->component('forms/index')->where('addressed.0.id', $form->id)->where('addressed.0.answered', false));
        $this->actingAs($outside)->get('/forms')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('addressed', []));

        // 参加していないグループには向けられない
        $other = Group::factory()->create();
        $state = ['title' => 't', 'scope' => 'group', 'groupId' => $other->getKey(), 'questions' => []];
        $this->actingAs($owner)->postJson("/forms/{$form->id}/save", ['version' => 1, 'content' => json_encode($state)])->assertStatus(422);
    }

    public function test_answering_validates_and_stores_one_response_per_member(): void
    {
        $owner = Member::factory()->create();
        $member = Member::factory()->create();
        $form = $this->form($owner);

        // 必須が空・選択肢にない値
        $this->actingAs($member)->post("/forms/{$form->id}/respond", ['answers' => ['color' => '緑']])
            ->assertSessionHasErrors(['q.name', 'q.color']);
        $this->assertSame(0, FormResponse::query()->count());

        $this->actingAs($member)->post("/forms/{$form->id}/respond", [
            'answers' => ['name' => ' 太郎 ', 'days' => ['日', '土'], 'score' => '4'],
            'other' => ['color' => '緑'],
        ])->assertRedirect("/forms/{$form->id}?sent=1");

        $response = FormResponse::query()->sole();
        $this->assertSame(['name' => '太郎', 'days' => ['土', '日'], 'score' => 4], $response->values());
        $this->assertSame(['color' => '緑'], $response->others());

        // 書き直すと同じ行が変わる
        $this->actingAs($member)->post("/forms/{$form->id}/respond", ['answers' => ['name' => '次郎', 'color' => '青']])->assertRedirect();
        $this->assertSame(1, FormResponse::query()->count());
        $this->assertSame('次郎', FormResponse::query()->sole()->values()['name']);

        // 書き直しを許さなければ断る
        $form->update(['allow_edit' => false]);
        $this->actingAs($member)->post("/forms/{$form->id}/respond", ['answers' => ['name' => '三郎', 'color' => '青']])->assertSessionHasErrors('form');
        $this->assertSame('次郎', FormResponse::query()->sole()->values()['name']);
    }

    public function test_a_closed_or_past_deadline_form_does_not_take_answers(): void
    {
        $owner = Member::factory()->create();
        $member = Member::factory()->create();
        $form = $this->form($owner, ['closes_at' => now()->subMinute()]);
        $answer = ['answers' => ['name' => 'x', 'color' => '赤']];

        $this->actingAs($member)->post("/forms/{$form->id}/respond", $answer)->assertSessionHasErrors('form');
        $this->actingAs($member)->get("/forms/{$form->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('form.status', 'closed')->where('canAnswer', false));

        // 受け付けを再開すると、過ぎた締め切りは外れる
        $this->actingAs($owner)->post("/forms/{$form->id}/status", ['status' => 'open'])->assertRedirect();
        $this->assertNull($form->refresh()->closes_at);
        $this->actingAs($member)->post("/forms/{$form->id}/respond", $answer)->assertRedirect("/forms/{$form->id}?sent=1");

        $this->actingAs($owner)->post("/forms/{$form->id}/status", ['status' => 'closed']);
        $this->actingAs($member)->post("/forms/{$form->id}/respond", $answer)->assertSessionHasErrors('form');
    }

    public function test_the_owner_sees_the_summary_individual_answers_and_csv(): void
    {
        $owner = Member::factory()->create();
        $a = Member::factory()->create(['name' => '=危ない名前']);
        $b = Member::factory()->create();
        $form = $this->form($owner);
        FormResponse::query()->create(['form_id' => $form->id, 'member_id' => $a->getKey(), 'answers' => ['answers' => ['name' => 'A', 'color' => '赤', 'days' => ['土'], 'score' => 5], 'other' => []]]);
        FormResponse::query()->create(['form_id' => $form->id, 'member_id' => $b->getKey(), 'answers' => ['answers' => ['name' => 'B', 'days' => ['土', '日'], 'score' => 3], 'other' => ['color' => '緑']]]);

        $json = $this->actingAs($owner)->getJson("/forms/{$form->id}/results")->assertOk()->json();
        $this->assertSame(2, $json['total']);
        $color = collect($json['summary'])->firstWhere('id', 'color');
        $this->assertSame([['label' => '赤', 'count' => 1], ['label' => '青', 'count' => 0]], $color['counts']);
        $this->assertSame(['緑'], $color['others']);
        $this->assertEquals(4, collect($json['summary'])->firstWhere('id', 'score')['average']);
        $this->assertNull(collect($json['summary'])->firstWhere('id', 'sec'));
        $this->assertSame($a->getKey(), $json['responses'][0]['member']['id']);

        $csv = (string) $this->actingAs($owner)->get("/forms/{$form->id}/results.csv")->assertOk()->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF回答日時,回答者,お名前,好きな色,来られる日,満足度", $csv);
        $this->assertStringContainsString("'=危ない名前", $csv);
        $this->assertStringContainsString('"土, 日"', $csv);
        $this->assertStringContainsString('その他: 緑', $csv);

        // 匿名なら名前を出さない
        $form->update(['anonymous' => true]);
        $json = $this->actingAs($owner)->getJson("/forms/{$form->id}/results")->json();
        $this->assertNull($json['responses'][0]['member']);
        $this->assertStringNotContainsString('回答者', $this->actingAs($owner)->get("/forms/{$form->id}/results.csv")->getContent());
    }

    public function test_respondents_see_the_summary_only_when_allowed_and_never_the_names(): void
    {
        $owner = Member::factory()->create();
        $member = Member::factory()->create();
        $form = $this->form($owner);

        $this->actingAs($member)->getJson("/forms/{$form->id}/results")->assertNotFound();
        $form->update(['show_summary' => true]);
        // 答えるまでは見えない
        $this->actingAs($member)->getJson("/forms/{$form->id}/results")->assertNotFound();
        FormResponse::query()->create(['form_id' => $form->id, 'member_id' => $member->getKey(), 'answers' => ['answers' => ['name' => 'x', 'color' => '赤'], 'other' => []]]);
        $this->actingAs($member)->getJson("/forms/{$form->id}/results")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('responses', null);
    }

    public function test_the_owner_can_copy_delete_and_remove_a_response(): void
    {
        $owner = Member::factory()->create();
        $member = Member::factory()->create();
        $form = $this->form($owner);
        $response = FormResponse::query()->create(['form_id' => $form->id, 'member_id' => $member->getKey(), 'answers' => ['answers' => ['name' => 'x'], 'other' => []]]);

        $this->actingAs($owner)->post("/forms/{$form->id}/copy")->assertRedirect();
        $copy = Form::query()->whereKeyNot($form->id)->sole();
        $this->assertSame(Form::STATUS_DRAFT, $copy->status);
        $this->assertSame('集まりのアンケート のコピー', $copy->title);
        $this->assertSame(0, $copy->responses()->count());

        $this->actingAs($member)->postJson("/forms/{$form->id}/responses/{$response->id}/delete")->assertNotFound();
        $this->actingAs($owner)->postJson("/forms/{$form->id}/responses/{$response->id}/delete")->assertOk();
        $this->assertSame(0, FormResponse::query()->count());

        $this->actingAs($owner)->post("/forms/{$form->id}/delete")->assertRedirect('/forms');
        $this->assertNull(Form::query()->find($form->id));
    }

    public function test_opening_needs_at_least_one_question(): void
    {
        $owner = Member::factory()->create();
        $form = $this->form($owner, ['status' => Form::STATUS_DRAFT, 'questions' => [['id' => 's', 'type' => 'section', 'title' => '見出し', 'description' => '', 'required' => false]]]);

        $this->actingAs($owner)->post("/forms/{$form->id}/status", ['status' => 'open'])->assertSessionHasErrors('status');
        $this->assertSame(Form::STATUS_DRAFT, $form->refresh()->status);
    }
}

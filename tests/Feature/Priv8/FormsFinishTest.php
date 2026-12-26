<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Forms\Actions\SubmitResponse;
use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormKitSource;
use App\Features\Priv8Forms\FormLinkCard;
use App\Features\Priv8Forms\FormNotices;
use App\Features\Priv8Forms\FormResponse;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: アンケートの「送ったあとに出す文」と「先着の人数」（form-after-submit、PRIV8_FORM_FINISH）。 */
class FormsFinishTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.forms' => true, 'priv8.form_finish' => true]);
    }

    private function form(Member $owner, array $over = []): Form
    {
        return Form::query()->create($over + [
            'owner_id' => $owner->getKey(),
            'scope' => Form::SCOPE_MEMBERS,
            'title' => '集まりの申し込み',
            'questions' => [['id' => 'go', 'type' => 'choice', 'title' => '参加', 'description' => '', 'required' => true, 'options' => ['行く', '行かない'], 'other' => false]],
            'status' => Form::STATUS_OPEN,
        ]);
    }

    private function answer(Member $member, Form $form, string $value = '行く')
    {
        return $this->actingAs($member)->post("/forms/{$form->id}/respond", ['answers' => ['go' => $value]]);
    }

    private function state(array $over = []): string
    {
        return (string) json_encode($over + ['title' => 't', 'scope' => 'members', 'allowEdit' => true, 'questions' => []]);
    }

    public function test_the_owner_sets_them_and_a_screen_that_does_not_send_them_leaves_them(): void
    {
        $owner = Member::factory()->create();
        $form = $this->form($owner);
        $save = fn (int $version, array $over) => $this->actingAs($owner)->postJson("/forms/{$form->id}/save", ['version' => $version, 'content' => $this->state($over)]);

        $save(1, ['thanks' => " 9 時に入口へ \n", 'responseLimit' => 20])->assertOk();
        $form->refresh();
        $this->assertSame(['9 時に入口へ', 20], [$form->thanks, $form->response_limit]);

        $save(2, [])->assertOk();
        $this->assertSame(20, $form->refresh()->response_limit);

        $save(3, ['responseLimit' => 0])->assertStatus(422);
        $save(3, ['thanks' => '', 'responseLimit' => null])->assertOk();
        $form->refresh();
        $this->assertSame([null, null], [$form->thanks, $form->response_limit]);
    }

    public function test_the_words_reach_only_those_who_have_answered(): void
    {
        [$owner, $member] = Member::factory()->count(2)->create();
        $form = $this->form($owner, ['thanks' => '合言葉は「たき火」']);

        $this->assertStringNotContainsString('たき火', html_entity_decode((string) $this->actingAs($member)->get("/forms/{$form->id}")->assertOk()->getContent()).json_encode(FormLinkCard::for($member, $form), JSON_UNESCAPED_UNICODE));
        $this->answer($member, $form)->assertRedirect("/forms/{$form->id}?sent=1");
        $this->get("/forms/{$form->id}?sent=1")->assertInertia(fn (AssertableInertia $page) => $page->where('thanks', '合言葉は「たき火」')->where('sent', true));
        // あとから開いても出る
        $this->get("/forms/{$form->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('thanks', '合言葉は「たき火」'));
    }

    public function test_the_last_place_closes_the_form_and_a_freed_place_opens_it(): void
    {
        [$owner, $a, $b, $c] = Member::factory()->count(4)->create();
        $form = $this->form($owner, ['response_limit' => 2]);

        $this->answer($a, $form)->assertSessionHasNoErrors();
        $this->actingAs($c)->get("/forms/{$form->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('form.placesLeft', 1)->where('canAnswer', true));
        $this->answer($b, $form)->assertSessionHasNoErrors();
        $this->answer($c, $form)->assertSessionHasErrors(['form' => '定員に達したため、受け付けを終えました']);
        $this->assertSame(2, FormResponse::query()->count());
        $this->get("/forms/{$form->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('form.status', 'closed')->where('form.placesLeft', 0)->where('canAnswer', false));
        $this->get('/forms')->assertInertia(fn (AssertableInertia $page) => $page->where('addressed.0.status', 'closed'));

        // 答えた人は枠を持ったまま書き直せる
        $this->actingAs($a)->get("/forms/{$form->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('canAnswer', true));
        $this->answer($a, $form, '行かない')->assertSessionHasNoErrors();
        $this->assertSame(2, FormResponse::query()->count());

        // 作った人の画面では受付中のまま（定員は人数と合わせて見せる）。回答を消すと次の人が入れる
        $this->actingAs($owner)->get("/forms/{$form->id}/edit")->assertInertia(fn (AssertableInertia $page) => $page->where('form.isOpen', true)->where('responseCount', 2)->where('finishOn', true));
        $this->postJson("/forms/{$form->id}/responses/".FormResponse::query()->where('member_id', $b->getKey())->value('id').'/delete')->assertOk();
        $this->answer($c, $form)->assertSessionHasNoErrors();
    }

    public function test_someone_who_checked_before_the_last_place_went_is_still_refused(): void
    {
        [$owner, $a, $b] = Member::factory()->count(3)->create();
        $form = $this->form($owner, ['response_limit' => 1]);
        $seenByB = Form::query()->withCount('responses')->findOrFail($form->id);
        $this->assertTrue($seenByB->isAccepting());
        app(SubmitResponse::class)($form, $a, ['answers' => ['go' => '行く'], 'other' => []]);

        $this->expectException(ValidationException::class);
        app(SubmitResponse::class)($seenByB, $b, ['answers' => ['go' => '行く'], 'other' => []]);
    }

    public function test_the_cards_say_how_many_places_are_left(): void
    {
        [$owner, $a, $b] = Member::factory()->count(3)->create();
        $form = $this->form($owner, ['response_limit' => 2]);
        $this->answer($a, $form);
        $line = fn () => (new FormKitSource)->cards($b, [$form->id])[$form->id]->toArray();

        $this->assertStringContainsString('先着 2人（あと 1人）', $line()['line']);
        $this->assertSame([2, false, true], array_values(array_intersect_key(FormLinkCard::for($b, $form->fresh()), ['limit' => 1, 'full' => 1, 'canAnswer' => 1])));
        $this->answer($owner, $form);
        $this->assertStringContainsString('定員に達しました', $line()['line']);
        $this->assertNull($line()['action']);
        $this->assertSame([2, true, false], array_values(array_intersect_key(FormLinkCard::for($b, $form->fresh()), ['limit' => 1, 'full' => 1, 'canAnswer' => 1])));
        $this->assertTrue(FormLinkCard::for($a, $form->fresh())['canAnswer']);
    }

    public function test_a_full_form_does_not_hurry_those_who_can_no_longer_answer(): void
    {
        [$owner, $a, $b] = Member::factory()->count(3)->create();
        $form = $this->form($owner, ['response_limit' => 1, 'closes_at' => now()->addHours(20), 'published_notified_at' => now()->subDays(3)]);
        $this->answer($a, $form);

        $this->assertSame(0, FormNotices::remind(now()));
        $form->update(['response_limit' => 2]);
        $this->assertSame(1, FormNotices::remind(now()));
        $this->assertCount(1, $b->notifications()->get());
    }

    public function test_switched_off_nothing_changes_and_what_was_set_is_kept(): void
    {
        [$owner, $a, $b] = Member::factory()->count(3)->create();
        $form = $this->form($owner, ['response_limit' => 1, 'thanks' => '9 時に入口へ']);
        config(['priv8.form_finish' => false]);

        $this->answer($a, $form)->assertSessionHasNoErrors();
        $this->answer($b, $form)->assertSessionHasNoErrors();
        $this->get("/forms/{$form->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('thanks', null)->where('form.responseLimit', null)->where('form.status', 'open'));
        $this->actingAs($owner)->get("/forms/{$form->id}/edit")->assertInertia(fn (AssertableInertia $page) => $page->where('finishOn', false)->where('form.thanks', ''));
        $this->postJson("/forms/{$form->id}/save", ['version' => 1, 'content' => $this->state(['thanks' => '', 'responseLimit' => null])])->assertOk();
        $this->assertSame([1, '9 時に入口へ'], [$form->refresh()->response_limit, $form->thanks]);
    }
}

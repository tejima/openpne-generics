<?php

namespace Tests\Feature\Site;

use App\Features\Priv8Forms\Form;
use App\Features\Priv8Forms\FormNotices;
use App\Features\Priv8Forms\FormResponse;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** アンケート: 電話などで聞いた人の分を、作った人が代わりに入れる（章 day5） */
class FormForSomeoneTest extends TestCase
{
    use RefreshDatabase;

    private Member $owner;

    private Form $form;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.forms' => true, 'priv8.form_finish' => true]);
        $this->owner = Member::factory()->create();
        $this->form = Form::query()->create(['owner_id' => $this->owner->getKey(), 'scope' => Form::SCOPE_MEMBERS, 'title' => '出欠', 'status' => Form::STATUS_OPEN, 'show_summary' => true,
            'questions' => [['id' => 'a', 'type' => 'choice', 'title' => '来られますか', 'description' => '', 'required' => true, 'options' => ['出る', '出ない'], 'other' => false]]]);
    }

    public function test_what_was_heard_by_phone_is_counted_with_the_others_and_marked(): void
    {
        $url = "/forms/{$this->form->id}/someone";
        $this->actingAs($this->owner)->post($url, ['name' => '田村 実', 'answers' => ['a' => '出る']])->assertRedirect("$url?sent=1");
        $this->actingAs($this->owner)->post($url, ['name' => '田村 実', 'answers' => ['a' => '出ない']]);
        $this->actingAs($this->owner)->post($url, ['name' => '原 弘美', 'answers' => ['a' => '出る']]);
        $this->actingAs($this->owner)->post("/forms/{$this->form->id}/respond", ['answers' => ['a' => '出る']]);
        $this->assertSame(3, FormResponse::query()->count());
        $this->actingAs($this->owner)->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('someone', ['田村 実', '原 弘美']));

        $results = $this->actingAs($this->owner)->getJson("/forms/{$this->form->id}/results")->assertOk()
            ->assertJsonPath('total', 3)->assertJsonPath('responses.0.proxyName', '田村 実')->assertJsonPath('responses.0.member', null);
        $this->assertSame([2, 1], array_column($results->json('summary.0.counts'), 'count'));
        $this->assertStringContainsString('田村 実（幹事が記入）', (string) $this->actingAs($this->owner)->get("/forms/{$this->form->id}/results.csv")->getContent());
        // ほかの人には、だれの分が入ったかは見えない
        $this->actingAs(Member::factory()->create())->getJson("/forms/{$this->form->id}/results")->assertDontSee('田村');
        // 自分で入れた分を、「新しい回答が来た」と知らせない
        $this->assertSame(0, FormNotices::digest(now()->addMinute()));
    }

    public function test_only_the_maker_of_an_open_named_form_may_fill_it_in(): void
    {
        $url = "/forms/{$this->form->id}/someone";
        $answer = ['name' => '田村 実', 'answers' => ['a' => '出る']];
        $this->actingAs(Member::factory()->create())->post($url, $answer)->assertNotFound();
        $this->actingAs($this->owner)->post($url, ['answers' => ['a' => '出る']])->assertSessionHasErrors('name');
        $this->actingAs($this->owner)->post($url, ['name' => '田村 実'])->assertSessionHasErrors('q.a');
        $this->form->update(['response_limit' => 1]);
        $this->actingAs($this->owner)->post($url, $answer)->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post($url, ['name' => '原 弘美'] + $answer)->assertSessionHasErrors('form');
        $this->form->update(['anonymous' => true]);
        $this->actingAs($this->owner)->post($url, $answer)->assertNotFound();
        $this->form->update(['anonymous' => false, 'status' => Form::STATUS_CLOSED]);
        $this->actingAs($this->owner)->get($url)->assertNotFound();
        $this->assertSame(1, FormResponse::query()->count());
    }
}

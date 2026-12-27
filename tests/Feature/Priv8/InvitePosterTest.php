<?php

namespace Tests\Feature\Priv8;

use App\Features\Auth\Actions\CreateInviteLink;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: 招待リンクの貼り紙（App\Features\Priv8InvitePoster） */
class InvitePosterTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_maker_gets_a_page_to_print_with_the_code_of_the_link(): void
    {
        $member = Member::factory()->create();
        $link = (new CreateInviteLink)($member, 7, 10);
        $this->actingAs($member)->get("/invite/links/{$link->id}/poster")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('priv8/invite-poster')->where('url', $link->url())->where('maxUses', 10)
            ->where('qr', fn (string $qr): bool => str_starts_with($qr, 'data:image/svg+xml;base64,')));
    }

    public function test_nobody_else_gets_it_and_a_link_that_ended_has_none(): void
    {
        $member = Member::factory()->create();
        $link = (new CreateInviteLink)($member, 7, null);
        $url = "/invite/links/{$link->id}/poster";
        $this->get($url)->assertRedirect('/login');
        $this->actingAs(Member::factory()->create())->get($url)->assertNotFound();
        $this->travel(8)->days();
        $this->actingAs($member)->get($url)->assertNotFound();
    }
}

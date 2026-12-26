<?php

namespace Tests\Feature\Priv8;

use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** priv8: 画面の案（/mockups/{name}、resources/priv8/mockups）。ログインしたメンバーだけが見る。 */
class MockupsTest extends TestCase
{
    use RefreshDatabase;

    public function test_members_see_a_mockup_and_guests_must_sign_in(): void
    {
        $this->get('/mockups/basic-pages')->assertRedirect();

        $this->actingAs(Member::factory()->create())->get('/mockups/basic-pages')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex');
    }

    public function test_an_unknown_mockup_is_not_found(): void
    {
        $member = Member::factory()->create();
        $this->actingAs($member)->get('/mockups/nothing-here')->assertNotFound();
        $this->actingAs($member)->get('/mockups/..%2F..%2F.env')->assertNotFound();
    }
}

<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Features\Member\MemberNameRules;
use App\Features\Priv8GroupFlags\GroupFlags;
use App\Features\Priv8GroupIcon\GroupIcon;
use App\Features\Priv8MemberNames\MemberNames;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\Priv8Emoji;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: 名前の2つの形と、名前に絵文字を使わない決まり（2026-12-19）。 */
class MemberNamesTest extends TestCase
{
    use RefreshDatabase;

    public function test_emoji_that_show_as_emoji_are_caught_and_text_symbols_pass(): void
    {
        foreach (['きのコ🍄Kinoko', 'Shield 🛡️', '1️⃣', '🇯🇵 Japan', 'OK 👍🏽'] as $s) {
            $this->assertTrue(Priv8Emoji::has($s), $s);
        }
        foreach (['Taro', 'FCK! Camp', 'はなこ★', 'うた♪', 'Camp Japan™', '©'] as $s) {
            $this->assertFalse(Priv8Emoji::has($s), $s);
        }
        $this->assertSame('きのコKinoko', Priv8Emoji::strip('きのコ🍄Kinoko'));
        $this->assertSame('Fire Team', Priv8Emoji::strip('🔥 Fire 👍🏽 Team 🛡️'));
        $this->assertSame('', Priv8Emoji::strip('🔥🔥'));
    }

    public function test_the_decorated_name_carries_the_badges_in_group_order(): void
    {
        $me = Member::factory()->create(['name' => 'Taro']);
        $plain = Member::factory()->create(['name' => 'Hanako']);
        $fire = Group::factory()->create();
        $admins = Group::factory()->create();
        $noBadge = Group::factory()->create();
        foreach ([$admins, $fire, $noBadge] as $g) {
            GroupMember::factory()->create(['group_id' => $g->id, 'member_id' => $me->id, 'role' => GroupRole::Member]);
        }
        GroupIcon::set($fire->id, '🔥');
        GroupIcon::set($admins->id, '🛡️');
        GroupIcon::set($noBadge->id, '🎪');
        GroupFlags::set($fire->id, ['as_badge' => true]);
        GroupFlags::set($admins->id, ['as_badge' => true]);

        $this->assertSame('Taro', MemberNames::plain($me));
        $this->assertSame('Taro🔥🛡️', MemberNames::decorated($me));
        $this->assertSame('Hanako', MemberNames::decorated($plain));
        // ジェネリックのアプリ（Stock・Map・Form）の参照は、名前が飾り付き
        $this->assertSame('Taro🔥🛡️', MemberNames::ref($me)['name']);
        $this->assertSame($me->id, MemberNames::ref($me)['id']);
        $this->assertNull(MemberNames::decorated(null));
    }

    public function test_flow_shows_the_authors_decorated_name(): void
    {
        $me = Member::factory()->create(['name' => 'Taro']);
        $admins = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $admins->id, 'member_id' => $me->id, 'role' => GroupRole::Member]);
        GroupIcon::set($admins->id, '🛡️');
        GroupFlags::set($admins->id, ['as_badge' => true]);
        $message = GroupMessage::factory()->create(['group_id' => $admins->id, 'member_id' => $me->id]);
        config(['openpne.surface_mode' => 'modern_default']);

        $this->actingAs($me)->get("/groups/{$admins->id}/talk")->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('page.messages.0.author.name', 'Taro🛡️'));
    }

    public function test_names_with_emoji_are_refused_for_members_and_groups(): void
    {
        $me = Member::factory()->create(['name' => 'Taro']);
        config(['openpne.surface_mode' => 'modern_default']);

        $this->actingAs($me)->post('/groups/edit', ['name' => '🔥 Fire', 'register_policy' => 'open', 'topic_read_access' => 'everyone', 'topic_post_authority' => 'members'])
            ->assertSessionHasErrors('name');
        $this->assertFalse(Group::where('name', '🔥 Fire')->exists());

        $v = validator(['name' => 'きのコ🍄'], ['name' => MemberNameRules::rules()]);
        $this->assertTrue($v->fails());
        $this->assertTrue(validator(['name' => 'はなこ★'], ['name' => MemberNameRules::rules()])->passes());
    }

    public function test_group_names_differ_by_case_and_an_old_emoji_name_can_stay(): void
    {
        $me = Member::factory()->create();
        config(['openpne.surface_mode' => 'modern_default']);
        $form = ['register_policy' => 'open', 'topic_read_access' => 'everyone', 'topic_post_authority' => 'members'];

        foreach (['camp', 'Camp', 'CAMP'] as $name) {
            $this->actingAs($me)->post('/groups/edit', ['name' => $name] + $form)->assertSessionHasNoErrors();
            $this->assertSame(1, Group::where('name', $name)->count());
        }

        $old = Group::factory()->create(['name' => '🔥 Fire']);
        GroupMember::factory()->create(['group_id' => $old->id, 'member_id' => $me->id, 'role' => GroupRole::Admin]);
        $this->actingAs($me)->post("/groups/edit?id={$old->id}", ['name' => '🔥 Fire', 'description' => '説明'] + $form)->assertSessionHasNoErrors();
        $this->assertSame('説明', $old->fresh()->description);
        $this->actingAs($me)->post("/groups/edit?id={$old->id}", ['name' => '🔥 Fires'] + $form)->assertSessionHasErrors('name');
    }
}

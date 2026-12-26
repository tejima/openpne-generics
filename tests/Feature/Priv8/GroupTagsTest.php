<?php

namespace Tests\Feature\Priv8;

use App\Features\Timeline\Actions\CreateTimelinePost;
use App\Features\Timeline\Data\TimelinePostFormData;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\BodyFormat;
use App\Support\BodyRenderer;
use App\Support\BodyText;
use App\Support\GroupTags;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** priv8: `#group name` links (App\Support\GroupTags) and tag links switched off (config/priv8.php). */
class GroupTagsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['priv8.hashtags' => false, 'priv8.group_tags' => true]);
    }

    // The rule, pinned to the same cases as resources/js/lib/group-tags.test.ts ---------------------

    public function test_the_shared_cases(): void
    {
        $shared = json_decode((string) file_get_contents(base_path('tests/Fixtures/group-tags-cases.json')), true);

        foreach ($shared['cases'] as $case) {
            $this->assertSame($case['ranges'], GroupTags::ranges($case['text'], $shared['groups']), json_encode($case['text'], JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_groups_come_longest_name_first(): void
    {
        $short = Group::factory()->create(['name' => 'campground']);
        $long = Group::factory()->create(['name' => 'campground 運営']);

        $this->assertSame([$long->getKey(), $short->getKey()], array_column(GroupTags::groups(), 'id'));
        $this->assertSame([['groupId' => $short->getKey(), 'offset' => 0, 'length' => 11]], GroupTags::ranges('#campground'));
    }

    // Rendering ----------------------------------------------------------------------------------

    public function test_a_plain_body_links_the_group_and_still_escapes_and_autolinks(): void
    {
        $group = Group::factory()->create(['name' => '運営<b>']);

        $html = (string) BodyText::render("#運営<b> で https://example.com/x\n<i>");

        $this->assertStringContainsString('<a href="'.url("/g{$group->id}").'" class="group-tag">#運営&lt;b&gt;</a> で ', $html);
        $this->assertStringContainsString('<a href="https://example.com/x"', $html);
        $this->assertStringContainsString("<br />\n&lt;i&gt;", $html);
    }

    public function test_a_markdown_body_links_the_group_outside_links_and_code(): void
    {
        $group = Group::factory()->create(['name' => 'priv8']);

        $html = (string) BodyRenderer::render("**見て** #priv8\n\n`#priv8`\n\n[#priv8](https://example.com/)", BodyFormat::Markdown);

        $this->assertSame(1, substr_count($html, 'class="group-tag"'));
        $this->assertStringContainsString('<a href="'.url("/g{$group->id}").'" class="group-tag">#priv8</a>', $html);
        $this->assertStringContainsString('<code>#priv8</code>', $html);
    }

    public function test_nothing_links_when_switched_off_or_when_groups_are_off(): void
    {
        Group::factory()->create(['name' => 'priv8']);

        config(['priv8.group_tags' => false]);
        $this->assertStringNotContainsString('group-tag', (string) BodyText::render('#priv8'));

        config(['priv8.group_tags' => true]);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);
        $this->assertStringNotContainsString('group-tag', (string) BodyText::render('#priv8'));
    }

    // The timeline: `#` names a group, not a tag ------------------------------------------------

    public function test_the_timeline_links_the_group_and_no_longer_links_tags(): void
    {
        $author = Member::factory()->create();
        $group = Group::factory()->create(['name' => 'priv8']);
        app(CreateTimelinePost::class)($author, new TimelinePostFormData(body: '#priv8 と #op4', visibility: Visibility::Members));

        $this->actingAs($author)->get('/timeline')
            ->assertOk()
            ->assertSee('<a href="'.url("/g{$group->id}").'" class="group-tag">#priv8</a> と #op4', false)
            ->assertDontSee('class="hashtag"', false);
    }

    public function test_tag_links_come_back_when_switched_on(): void
    {
        config(['priv8.hashtags' => true]);
        $author = Member::factory()->create();
        app(CreateTimelinePost::class)($author, new TimelinePostFormData(body: '#op4', visibility: Visibility::Members));

        $this->actingAs($author)->get('/timeline')->assertOk()->assertSee('class="hashtag"', false);
    }

    // The shared list the client renders and picks from -------------------------------------------

    public function test_a_member_page_shares_the_groups(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $group = Group::factory()->create(['name' => 'priv8']);
        $member = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);

        $this->actingAs($member)
            ->get("/groups/{$group->getKey()}/talk")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('groupTags', [['id' => $group->getKey(), 'name' => 'priv8']]));
    }

    public function test_an_at_name_links_the_member_but_not_inside_an_address_or_under_a_hash(): void
    {
        $hanako = Member::factory()->create(['name' => '花子']);
        $this->actingAs(Member::factory()->create());

        $html = (string) BodyText::render('@花子 さんと mail@花子 と #花子');

        $this->assertStringContainsString('<a href="'.url("/m{$hanako->id}").'" class="group-tag">@花子</a> さんと', $html);
        $this->assertStringNotContainsString('>#花子<', $html);
        $this->assertSame(1, substr_count($html, 'class="group-tag"'));
    }

    /** priv8: グループ名を変えても、書き込みの「#以前の名前」はそのグループへのリンクで、今の名前で出る（2026-12-18） */
    public function test_a_renamed_group_keeps_its_old_tags_and_shows_the_new_name(): void
    {
        $group = Group::factory()->create(['name' => 'road-to-2027']);
        $group->update(['name' => 'Road to 2027']);
        $group->update(['name' => 'Road']);

        $this->assertDatabaseHas('priv8_group_former_names', ['group_id' => $group->id, 'name' => 'road-to-2027']);
        $this->assertDatabaseHas('priv8_group_former_names', ['group_id' => $group->id, 'name' => 'Road to 2027']);

        $html = GroupTags::render('前は #Road to 2027 で、その前は #road-to-2027 だった。今は #road', fn (string $s): string => e($s));
        $this->assertSame(3, substr_count($html, url("/g{$group->id}").'"'));
        $this->assertSame(3, substr_count($html, '>#Road<'));
        $this->assertStringNotContainsString('#road-to-2027', $html);
    }

    /** 以前の名前を、ほかのグループが今の名前として使っていれば、そちらが勝つ */
    public function test_a_former_name_another_group_now_uses_goes_to_that_group(): void
    {
        $old = Group::factory()->create(['name' => 'general']);
        $old->update(['name' => 'General Old']);
        $new = Group::factory()->create(['name' => 'General']);

        $ranges = GroupTags::ranges('#general');
        $this->assertSame($new->id, $ranges[0]['groupId']);
    }
}

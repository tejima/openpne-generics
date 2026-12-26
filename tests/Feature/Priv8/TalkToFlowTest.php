<?php

namespace Tests\Feature\Priv8;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** priv8: トークの画面を Flow へ送る（talk-to-flow、App\Features\Priv8Flow\TalkToFlow）。 */
class TalkToFlowTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $me;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->group = Group::factory()->create();
        $this->me = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->me->id]);
    }

    public function test_off_by_default_the_talk_screen_stays(): void
    {
        $this->actingAs($this->me)->get("/groups/{$this->group->id}/talk")->assertOk();
    }

    public function test_the_talk_screen_opens_the_same_groups_flow(): void
    {
        config(['priv8.talk_to_flow' => true]);
        $message = GroupMessage::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->me->id]);
        $talk = "/groups/{$this->group->id}/talk";
        $flow = "/flow/{$this->group->id}";

        $this->actingAs($this->me)->get($talk)->assertRedirect($flow);
        $this->get("{$talk}?m={$message->id}&before=x")->assertRedirect("{$flow}?m={$message->id}");
        $this->followingRedirects()->get("/groups/{$this->group->id}/timeline")->assertOk()
            ->assertInertia(fn ($p) => $p->component('priv8/flow')->where('current.id', $this->group->id));
    }

    public function test_the_requests_flow_itself_uses_are_untouched(): void
    {
        config(['priv8.talk_to_flow' => true]);
        $talk = "/groups/{$this->group->id}/talk";

        $this->actingAs($this->me)->postJson($talk, ['body' => 'やあ'])->assertCreated();
        $this->getJson("{$talk}/messages")->assertOk();
        $this->postJson("{$talk}/read")->assertNoContent();
    }

    public function test_a_guest_a_hidden_group_and_talk_turned_off_answer_as_before(): void
    {
        config(['priv8.talk_to_flow' => true]);
        $talk = "/groups/{$this->group->id}/talk";
        $this->get($talk)->assertRedirect('/login');

        $this->actingAs($this->me)->followingRedirects()->get('/groups/999999/talk')->assertNotFound();

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->get($talk)->assertNotFound();
    }
}

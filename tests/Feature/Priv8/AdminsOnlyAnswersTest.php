<?php

namespace Tests\Feature\Priv8;

use App\Features\Group\GroupRole;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\Reactions\ReactionVocabulary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** priv8: 書き込みを管理者だけにしたグループは、トークもトピックへの答えも管理者だけ。イベントはだれでも（2026-12-17）。上流は答えを全員に開けている */
class AdminsOnlyAnswersTest extends TestCase
{
    use RefreshDatabase;

    public function test_答えられるのは管理者だけで_イベントは全員(): void
    {
        foreach ([Feature::GroupTopic, Feature::GroupEvent, Feature::GroupTalk, Feature::Reactions] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        $group = Group::factory()->create(['topic_post_authority' => TopicPostAuthority::AdminsOnly]);
        [$admin, $member] = [$this->joined($group, GroupRole::Admin), $this->joined($group, GroupRole::Member)];
        $by = ['group_id' => $group->getKey(), 'member_id' => $admin->getKey()];
        $topic = GroupTopic::factory()->create($by);
        $event = GroupEvent::factory()->create([...$by, 'open_date' => now()->addMonth()->toDateString(), 'application_deadline' => null, 'capacity' => null]);
        $message = GroupMessage::factory()->create($by);
        $emoji = ReactionVocabulary::all()[0];

        $closed = ["/topics/{$topic->getKey()}/reactions", "/groups/{$group->getKey()}/talk/messages/{$message->getKey()}/reactions"];
        foreach ($closed as $url) {
            $this->actingAs($member)->postJson($url, ['emoji' => $emoji])->assertNotFound();
            $this->actingAs($admin)->postJson($url, ['emoji' => $emoji])->assertSuccessful();
        }
        $this->actingAs($member)->post("/topics/{$topic->getKey()}/comments", ['body' => 'はい'])->assertNotFound();
        $this->actingAs($member)->postJson("/events/{$event->getKey()}/reactions", ['emoji' => $emoji])->assertSuccessful();
        $this->actingAs($member)->post("/events/{$event->getKey()}/comments", ['body' => '行きます'])->assertRedirect();
        $this->assertSame([0, 1], [$topic->comments()->count(), $event->comments()->count()]);
    }

    private function joined(Group $group, GroupRole $role): Member
    {
        $member = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey(), 'role' => $role]);

        return $member;
    }
}

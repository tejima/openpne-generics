<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8Flow\ReactionEmoji;
use App\Features\Reactions\ReactionVocabulary;
use Tests\Feature\GroupTalk\TalkReactionTestCase;

/** priv8: リアクションを全部の絵文字から選ぶ（priv8-flow-emoji-picker）。 */
class FlowEmojiReactionTest extends TalkReactionTestCase
{
    public function test_any_emoji_in_the_picker_can_be_a_reaction_and_others_are_refused(): void
    {
        $group = $this->group();
        $message = $this->message($group);
        $reader = $this->memberOf($group);

        // 一覧の絵文字なら、上流の8個に無くても付く（ZWJ の並び・旗も）
        foreach (['🍕', '🐈‍⬛', '🇯🇵', '👩‍💻'] as $emoji) {
            $this->assertNotContains($emoji, ReactionVocabulary::all());
            $this->react($reader, $group, $message, $emoji)->assertSuccessful();
        }
        $this->assertDatabaseHas('reactions', ['emoji' => '🍕', 'member_id' => $reader->getKey()]);

        // 一覧に無いもの（絵文字でない字、Emoji 16 の新しい絵文字、肌の色の違い）は断る
        foreach (['abc', "\u{1FAE9}", '👍🏽'] as $emoji) {
            $this->react($reader, $group, $message, $emoji)->assertUnprocessable();
        }

        // 外すのは今までどおり
        $this->unreact($reader, $group, $message, '🍕')->assertSuccessful();
        $this->assertDatabaseMissing('reactions', ['emoji' => '🍕', 'member_id' => $reader->getKey()]);
    }

    public function test_the_accepted_set_keeps_the_upstream_vocabulary_and_fits_the_column(): void
    {
        $accepted = ReactionVocabulary::accepted();
        foreach (ReactionVocabulary::all() as $emoji) {
            $this->assertContains($emoji, $accepted);
        }
        $this->assertGreaterThan(1500, count(ReactionEmoji::all()));
        $this->assertSame(count($accepted), count(array_unique($accepted)));
        // reactions.emoji は 32 文字まで
        $this->assertLessThanOrEqual(32, max(array_map('mb_strlen', $accepted)));
    }
}

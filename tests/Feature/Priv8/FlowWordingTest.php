<?php

namespace Tests\Feature\Priv8;

use Tests\TestCase;

/** priv8: 呼び名の試し（App\Features\Priv8Wording\WordingLoader）。 */
class FlowWordingTest extends TestCase
{
    public function test_japanese_server_text_calls_talk_flow_but_keeps_token(): void
    {
        app()->setLocale('ja');
        $lines = trans()->getLoader()->load('ja', '*', '*');
        $this->assertSame(':nameさんが%community%のFlowに投稿しました。', $lines[':name posted in %community% talk.']);
        $this->assertStringContainsString('Flow', __('Talk'));
        $this->assertStringContainsString('トークン', __('Access tokens'));

        app()->setLocale('en');
        $this->assertSame('Talk', __('Talk'));
    }
}

<?php

namespace Tests\Feature\Priv8;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** priv8: 管理人の返事を考えさせる依頼文（openpne-local の responder.php）。2026-12-27 の点検で見つけた、事実と違う返事を防ぐ決まり */
class ManagerResponderTest extends TestCase
{
    private function responder(string $mode, string $input): ProcessResult
    {
        return Process::input($input)->run([PHP_BINARY, base_path('.agents/skills/openpne-local/scripts/responder.php'), $mode]);
    }

    /** @param list<array{member_id: int, by: string, body: string}> $before */
    private function context(array $before = []): array
    {
        return ['owner_id' => 1, 'ai_id' => 2, 'member_id' => 1, 'member_name' => 'オーナー', 'kind' => 'room', 'ai_name' => '管理人',
            'body' => '幹部だけの秘密の部屋がほしい', 'before' => $before, 'guide' => 'http://localhost/diary/new', 'url' => 'http://localhost'];
    }

    public function test_the_manager_is_told_what_it_cannot_do_before_and_after_the_operation(): void
    {
        $first = $this->responder('prompt', (string) json_encode($this->context()))->output();
        $second = $this->responder('followup', (string) json_encode(['context' => $this->context(), 'answer' => '', 'done' => '- 作った', 'failed' => '']))->output();

        foreach ([$first, $second] as $prompt) {
            $this->assertStringContainsString('グループは隠せない', $prompt);
            $this->assertStringContainsString('色の番号', $prompt);
        }
        $this->assertStringContainsString('この SNS を公開して', $first);
        $this->assertStringNotContainsString('この SNS を公開して', $second);
    }

    public function test_the_first_diary_is_suggested_only_once(): void
    {
        $url = '書く画面: http://localhost/diary/new';
        $this->assertStringContainsString($url, $this->responder('prompt', (string) json_encode($this->context([
            ['member_id' => 2, 'by' => '管理人', 'body' => 'いまは、日記やグループだけにしてあります。'],
        ])))->output());
        $this->assertStringNotContainsString($url, $this->responder('prompt', (string) json_encode($this->context([
            ['member_id' => 2, 'by' => '管理人', 'body' => '最初の日記を書いてみませんか。'],
        ])))->output());
    }

    public function test_a_line_break_written_as_letters_becomes_a_line_break(): void
    {
        $answer = (string) json_encode(['reply' => '作りました。\n見てください。'], JSON_UNESCAPED_UNICODE);
        $this->assertSame("作りました。\n見てください。", $this->responder('final', (string) json_encode(['reply' => '', 'answer' => $answer]))->output());
    }

    #[DataProvider('answers')]
    public function test_a_broken_answer_is_noticed(string $answer, bool $readable): void
    {
        $this->assertSame($readable, $this->responder('readable', $answer)->successful());
    }

    public static function answers(): array
    {
        return ['読める' => ['はい。{"reply": "しました"}', true], '括弧が多い' => ['{"reply": "しました", "groups": [{"op": "make"}}]}', false], '空' => ['', false]];
    }
}

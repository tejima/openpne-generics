<?php

namespace Tests\Feature\Priv8;

use App\Features\GroupTalk\GroupTalkCursor;
use App\Features\GroupTalk\Queries\GroupTalkMessages;
use App\Models\Group;
use App\Models\GroupMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * priv8: 新着の確認（after）・遡り（before・upTo）・飛ぶ読み込み（around）は、件数が増えても、読む位置まで索引で一気に飛ぶ
 * （flow-endless-scale）。飛べないと、開いている人ごとの4秒に1回の確認が、チャンネルを端から見ることになる。
 */
class FlowMessageSeekPlanTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, list<string>}> 読み方と、期待する索引の範囲 */
    public static function reads(): array
    {
        return [
            'after' => ['after', ['created_at>?']],
            'before' => ['before', ['created_at<?']],
            'upTo' => ['upTo', ['created_at<?', 'created_at>?']],
            'around' => ['around', ['created_at<?', 'created_at>?']],
        ];
    }

    /** @param list<string> $ranges */
    #[DataProvider('reads')]
    public function test_each_read_seeks_to_the_cursor(string $read, array $ranges): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('priv8 と メンバーのいるサイトは SQLite なので、SQLite の読み方だけを確かめる');
        }
        [$group, $messages] = $this->room();

        $queries = [];
        DB::listen(function (QueryExecuted $q) use (&$queries): void {
            if (str_contains($q->sql, 'from "group_messages"') && str_contains($q->sql, 'created_at')) {
                $queries[] = [$q->sql, $q->bindings];
            }
        });
        app(GroupTalkMessages::class)->{$read}($group, GroupTalkCursor::of($messages[2]));

        $plans = array_map(
            fn (array $q): string => implode("\n", array_column(DB::select('EXPLAIN QUERY PLAN '.$q[0], $q[1]), 'detail')),
            $queries,
        );
        $this->assertCount(count($ranges), $plans);
        foreach ($ranges as $i => $range) {
            $this->assertStringContainsString("(group_id=? AND {$range})", $plans[$i]);
        }
    }

    public function test_messages_of_one_second_are_split_at_the_cursor_exactly(): void
    {
        [$group, $messages] = $this->room();
        $ids = array_map(fn (GroupMessage $m): int => (int) $m->getKey(), $messages);
        $read = app(GroupTalkMessages::class);
        $cursor = GroupTalkCursor::of($messages[2]);

        $this->assertSame(array_slice($ids, 3), $read->after($group, $cursor)->messages->modelKeys());
        $this->assertSame(array_slice($ids, 0, 2), $read->before($group, $cursor)->messages->modelKeys());
        $this->assertSame(array_slice($ids, 0, 3), $read->upTo($group, $cursor)->messages->modelKeys());
        $this->assertSame($ids, $read->around($group, $cursor)->messages->modelKeys());
    }

    /** @return array{Group, list<GroupMessage>} 前の秒に1件・同じ秒に3件・次の秒に1件 */
    private function room(): array
    {
        $group = Group::factory()->create();
        $messages = [];
        foreach (['21:59:59', '22:00:00', '22:00:00', '22:00:00', '22:00:01'] as $time) {
            $message = GroupMessage::factory()->create(['group_id' => $group->id]);
            $message->forceFill(['created_at' => CarbonImmutable::parse("2026-12-24 {$time}")])->saveQuietly();
            $messages[] = $message;
        }

        return [$group, $messages];
    }
}

<?php

namespace Tests\Feature\Priv8;

use App\Features\Priv8AiManager\GroupOperation;
use App\Models\Group;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** priv8: サーバーの中の管理人が、頼まれた時間の枠を Flow に作る（priv8:group:slot） */
class AiManagerSlotTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        config(['priv8.flow_time_slots' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-26 21:00', config('app.timezone')));
        Member::factory()->create(['name' => 'オーナー', 'email' => 'owner@example.com']);
        $this->group = Group::factory()->create(['name' => '全体連絡']);
    }

    /** @return array<string, mixed> */
    private function slot(array $options = []): array
    {
        Artisan::call('priv8:group:slot', $options + ['group' => '全体連絡', 'title' => '朝会', '--at' => '09:00', '--minutes' => 15,
            '--repeat' => 'daily', '--art' => 'morning', '--by' => 'owner@example.com', '--actor' => 'ai-manager', '--json' => true]);

        return json_decode(Artisan::output(), true);
    }

    public function test_it_makes_the_next_morning_once(): void
    {
        $result = $this->slot();
        $this->assertTrue($result['ok']);
        $this->assertSame('「全体連絡」に、時間の枠「朝会」（12月27日 9:00 から 15 分、毎日）を作りました。', $result['results'][0]['message']);
        $this->assertSame('unchanged', $this->slot()['results'][0]['outcome']);

        $row = DB::table('priv8_flow_slots')->sole();
        $this->assertSame(['朝会', 'daily'], [$row->title, $row->recurrence]);
        $this->assertSame(15.0, (float) CarbonImmutable::parse($row->starts_at)->diffInMinutes($row->ends_at));
        $this->assertSame(['done', 'unchanged'], GroupOperation::query()->orderBy('id')->pluck('outcome')->all());
    }

    public function test_it_refuses_what_it_cannot_make(): void
    {
        $this->assertFalse($this->slot(['--at' => 'あさ'])['ok']);
        $this->assertFalse($this->slot(['--at' => '2026-12-25T09:00', '--repeat' => 'none'])['ok']);
        $this->assertFalse($this->slot(['--repeat' => 'hourly'])['ok']);
        $this->assertFalse($this->slot(['group' => 'ない所'])['ok']);
        config(['priv8.flow_time_slots' => false]);
        $this->assertFalse($this->slot()['ok']);
        $this->assertSame(0, DB::table('priv8_flow_slots')->count());
    }
}

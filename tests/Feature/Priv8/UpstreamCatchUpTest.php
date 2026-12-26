<?php

declare(strict_types=1);

namespace Tests\Feature\Priv8;

use App\Database\StoredTime;
use App\Features\Priv8Nav\NavMenu;
use App\Models\GroupMember;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** priv8: 上流の新しい作り（時刻は UTC でしまう・グループごとの通知の設定）に、priv8 の表がついていくこと。 */
class UpstreamCatchUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_silenced_channel_becomes_the_level_none(): void
    {
        [$silenced, $muted, $loud] = [
            GroupMember::factory()->create(['talk_notify_level' => 'mentions']),
            GroupMember::factory()->create(['talk_notify_level' => 'mentions']),
            GroupMember::factory()->create(),
        ];
        DB::table('priv8_flow_silenced')->insert(['member_id' => $silenced->member_id, 'group_id' => $silenced->group_id, 'created_at' => now(), 'updated_at' => now()]);

        (require database_path('migrations/2027_01_04_000010_move_priv8_flow_silence_to_the_talk_notify_level.php'))->up();

        $this->assertSame(
            [$silenced->id => 'none', $muted->id => 'mentions', $loud->id => null],
            DB::table('group_members')->whereIn('id', [$silenced->id, $muted->id, $loud->id])->orderBy('id')->pluck('talk_notify_level', 'id')->all(),
        );
    }

    public function test_priv8_times_are_stored_in_utc_and_read_on_the_site_clock(): void
    {
        config(['app.timezone' => 'Asia/Tokyo']);
        $at = CarbonImmutable::parse('2026-12-26 08:30:00', 'Asia/Tokyo');
        $doc = NavMenu::page();
        $doc->forceFill(['last_edited_at' => $at])->save();

        $raw = DB::table('priv8_docs')->where('id', $doc->id)->value('last_edited_at');
        $this->assertSame('2026-12-25 23:30:00', substr((string) $raw, 0, 19));
        $this->assertTrue($at->equalTo($doc->refresh()->last_edited_at));
        $this->assertSame('08:30', $doc->last_edited_at->format('H:i'));
        $this->assertTrue($at->equalTo(StoredTime::parse($raw)));
    }
}

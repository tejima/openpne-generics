<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * priv8: トークの返信の知らせが、メンションの設定から分かれた（上流 #1883）。
 * 返信の知らせは前からメンションの設定に従っていたので、選んであった分をそのまま引き継ぐ。止めていた人に、急に届き始めないようにする。
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now()->utc();
        DB::table('member_notification_settings')->where('kind', 'group_talk_mention')->orderBy('id')->chunk(500, function ($rows) use ($now): void {
            DB::table('member_notification_settings')->insertOrIgnore($rows->map(fn (object $row): array => [
                'member_id' => $row->member_id, 'kind' => 'group_talk_reply', 'channel' => $row->channel, 'is_enabled' => $row->is_enabled, 'created_at' => $now, 'updated_at' => $now,
            ])->all());
        });
        if (DB::table('mail_templates')->where('key', 'group-talk-mention')->where('is_enabled', false)->exists()) {
            DB::table('mail_templates')->insertOrIgnore(['key' => 'group-talk-reply', 'is_enabled' => false, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void {}
};

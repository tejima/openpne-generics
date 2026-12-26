<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * priv8: 「何も通知しない」にしたチャンネルを、上流のグループごとの通知の設定（なし）に移す。それまでは上流に「なし」が
 * 無く、ミュート + priv8_flow_silenced の印で表していた。表は残す（読まない）。
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('priv8_flow_silenced')->orderBy('id')->each(function (object $row): void {
            DB::table('group_members')->where('member_id', $row->member_id)->where('group_id', $row->group_id)
                ->update(['talk_notify_level' => 'none']);
        });
    }

    public function down(): void
    {
        DB::table('group_members')->where('talk_notify_level', 'none')->update(['talk_notify_level' => 'mentions']);
    }
};

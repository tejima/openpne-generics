<?php

use App\Features\Priv8Manager\ManagerDesk;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * priv8: もう動いているサイトの管理人も「AI管理人」と呼ぶ（2026-12-27）。
 * するのは config/priv8_sites.php に名前のあるサイトだけ。ほかの人の SNS では、前からの管理人の名前を変えない。
 * 管理人に別のニックネームを付けていれば、触らない。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! array_key_exists((string) parse_url((string) config('app.url'), PHP_URL_HOST), (array) config('priv8_sites'))) {
            return;
        }
        $admins = DB::table('members')->whereNull('owner_member_id')->whereNotNull('admin_granted_at')->pluck('id');
        $manager = DB::table('members')->where('name', 'コミュニティ管理人')->whereIn('owner_member_id', $admins)->orderBy('id')->value('id');
        if ($manager !== null) {
            DB::table('members')->where('id', $manager)->update(['name' => ManagerDesk::NAME, 'updated_at' => now()]);
        }
        // 呼び名の控えは、前の名前のまま残っているときだけそろえる
        $kept = DB::table('priv8_site_values')->where('name', ManagerDesk::RENAMED)->value('value');
        $kept = $kept === null ? null : json_decode((string) $kept, true);
        if ($manager !== null && (int) ($kept['id'] ?? 0) === (int) $manager) {
            DB::table('priv8_site_values')->where('name', ManagerDesk::RENAMED)->update(['value' => json_encode(['name' => ManagerDesk::NAME] + $kept), 'updated_at' => now()]);
        }
    }

    public function down(): void {}
};

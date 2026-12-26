<?php

namespace App\Features\Priv8GroupAdmins;

use App\Models\Group;
use Illuminate\Support\Facades\DB;

/**
 * priv8: Flow の書き込みの中の一斉通知。「@everyone」はそのチャンネルのグループ、「@グループ名」はそのグループ
 * （以前の名前も。比べ方は「#グループ名」と同じで、大文字・小文字と空白・-・_ の違いを無視する）。
 * 「@」は行の頭か空白のすぐ後ろだけ。名前の後ろに英数字が続けば別の語とみなす。
 */
class GroupMentions
{
    /** @return list<int> 一斉通知の宛先のグループ（重複なし、書かれた順） */
    public static function targets(string $body, Group $current): array
    {
        if (! str_contains($body, '@') && ! str_contains($body, '＠')) {
            return [];
        }
        $names = [['id' => (int) $current->getKey(), 'name' => 'everyone']];
        // 「#」のリンクの設定とは関係なく、グループの今の名前と以前の名前（priv8_group_former_names）を読む
        foreach (Group::query()->get(['id', 'name']) as $g) {
            $names[] = ['id' => (int) $g->id, 'name' => (string) $g->name];
        }
        foreach (DB::table('priv8_group_former_names')->get(['group_id', 'name']) as $row) {
            $names[] = ['id' => (int) $row->group_id, 'name' => (string) $row->name];
        }
        usort($names, fn (array $a, array $b): int => mb_strlen($b['name']) <=> mb_strlen($a['name']));

        $chars = mb_str_split($body);
        $count = count($chars);
        $found = [];
        for ($i = 0; $i < $count; $i++) {
            if (($chars[$i] !== '@' && $chars[$i] !== '＠') || ($i > 0 && preg_match('/^[\s\p{Z}]$/u', $chars[$i - 1]) !== 1)) {
                continue;
            }
            foreach ($names as $n) {
                $name = mb_str_split($n['name']);
                $length = count($name);
                if ($length === 0 || $i + 1 + $length > $count) {
                    continue;
                }
                $same = true;
                foreach ($name as $k => $c) {
                    if (self::fold($c) !== self::fold($chars[$i + 1 + $k])) {
                        $same = false;
                        break;
                    }
                }
                $next = $chars[$i + 1 + $length] ?? '';
                if (! $same || (preg_match('/^[A-Za-z0-9_]$/', $name[$length - 1]) === 1 && preg_match('/^[A-Za-z0-9_]$/', $next) === 1)) {
                    continue;
                }
                $found[$n['id']] = true;
                $i += $length;
                break;
            }
        }

        return array_keys($found);
    }

    private static function fold(string $char): string
    {
        return $char === '-' || $char === '_' ? ' ' : mb_strtolower($char);
    }
}

<?php

namespace App\Features\Priv8GroupIcon;

use App\Features\Priv8Site\SiteValues;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * priv8: グループのアイコンにする絵文字（1文字だけ）。/flow ではチャンネル名の前の「#」の代わりに出る
 * （2026-12-16）。グループの編集画面で、グループの管理者が決める（Priv8GroupController）。
 */
class GroupIcon
{
    /** 絵文字1文字（国旗・肌の色・ZWJ でつないだものも1文字）かどうか */
    public static function valid(string $emoji): bool
    {
        // preg の \X は、古い PCRE では続いた絵文字をまとめて 1 文字に数える（上流の SearchExcerpt と同じ事情）
        if (grapheme_strlen($emoji) !== 1) {
            return false;
        }

        // 絵文字の範囲の文字を含む（ひらがな・英数字の1文字は通さない）
        return preg_match('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{2300}-\x{23FF}\x{2190}-\x{21FF}\x{3030}\x{303D}\x{3297}\x{3299}\x{00A9}\x{00AE}\x{203C}\x{2049}\x{2122}\x{2139}\x{24C2}\x{25A0}-\x{25FF}]/u', $emoji) === 1;
    }

    public static function of(int $groupId): ?string
    {
        return self::many([$groupId])[$groupId] ?? null;
    }

    /**
     * @param  list<int>  $groupIds
     * @return array<int, string>
     */
    public static function many(array $groupIds): array
    {
        if ($groupIds === []) {
            return [];
        }

        return DB::table('priv8_group_icons')->whereIn('group_id', $groupIds)->pluck('emoji', 'group_id')
            ->mapWithKeys(fn ($e, $id) => [(int) $id => (string) $e])->all();
    }

    /** 空なら消す */
    public static function set(int $groupId, ?string $emoji): void
    {
        $emoji = Str::trim((string) $emoji);
        if ($emoji === '') {
            DB::table('priv8_group_icons')->where('group_id', $groupId)->delete();

            return;
        }
        self::usePicture($groupId, false);
        DB::table('priv8_group_icons')->updateOrInsert(['group_id' => $groupId], ['emoji' => $emoji, 'updated_at' => now(), 'created_at' => now()]);
    }

    /** Flow でも、絵文字の代わりにグループの画像を出すか（manager-image。管理人に頼んで画像にしたグループだけ） */
    public static function usesPicture(int $groupId): bool
    {
        return (bool) config('priv8.manager_image') && app(SiteValues::class)->get("group-picture.{$groupId}") === true;
    }

    public static function usePicture(int $groupId, bool $use): void
    {
        if (self::usesPicture($groupId) !== $use) {
            app(SiteValues::class)->set("group-picture.{$groupId}", $use ? true : null);
        }
    }
}

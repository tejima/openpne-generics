<?php

namespace App\Features\Priv8AiManager;

use App\Models\Group;
use App\Models\Member;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * priv8: コマンドに渡されたグループ・メンバーの指定を探す。グループは id か名前、メンバーは id・メールアドレス・名前。
 * 名前は完全一致（大文字・小文字は区別しない）。メンバーの名前で当たらなければ、末尾の敬称（さん・くん・ちゃん・様など。AI が
 * 頼みの文面のまま渡してくる）を外して探し直す。見つからない・同じ名前が複数あるときは LookupFailed（候補の id 付き）。
 */
class Lookup
{
    public static function group(string $given): Group
    {
        $given = Str::trim($given);
        if ($given === '') {
            throw new LookupFailed('グループが指定されていません。');
        }
        if (ctype_digit($given) && ($group = Group::find((int) $given)) !== null) {
            return $group;
        }

        $found = Group::query()->whereRaw('LOWER(name) = ?', [Str::lower($given)])->orderBy('id')->get();
        if ($found->count() === 1) {
            return $found->first();
        }
        if ($found->isEmpty()) {
            throw new LookupFailed("「{$given}」というグループはありません。");
        }

        throw new LookupFailed("「{$given}」という名前のグループが複数あります（id: {$found->pluck('id')->implode(', ')}）。id で指定してください。");
    }

    public static function member(string $given): Member
    {
        $given = Str::trim($given);
        if ($given === '') {
            throw new LookupFailed('メンバーが指定されていません。');
        }
        if (ctype_digit($given) && ($member = Member::find((int) $given)) !== null) {
            return $member;
        }
        if (str_contains($given, '@') && ($member = Member::where('email', Str::lower($given))->first()) !== null) {
            return $member;
        }

        $found = self::membersNamed($given);
        $bare = preg_replace('/\s*(さん|くん|君|ちゃん|様|さま|氏)$/u', '', $given);
        if ($found->isEmpty() && $bare !== null && $bare !== '' && $bare !== $given) {
            $found = self::membersNamed($bare);
        }
        if ($found->count() === 1) {
            return $found->first();
        }
        if ($found->isEmpty()) {
            throw new LookupFailed("「{$given}」というメンバーはいません。");
        }

        throw new LookupFailed("「{$given}」という名前のメンバーが複数います（id: {$found->pluck('id')->implode(', ')}）。id で指定してください。");
    }

    /** @return Collection<int, Member> */
    private static function membersNamed(string $name): Collection
    {
        return Member::query()->whereRaw('LOWER(name) = ?', [Str::lower($name)])->orderBy('id')->get();
    }
}

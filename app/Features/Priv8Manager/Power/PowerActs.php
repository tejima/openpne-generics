<?php

namespace App\Features\Priv8Manager\Power;

use App\Features\Member\Actions\AdministratorRoleResult;
use App\Features\Member\Actions\AllowMemberLogin;
use App\Features\Member\Actions\GrantAdministrator;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Features\Member\Actions\RevokeAdministrator;
use App\Features\Member\Actions\WithdrawMember;
use App\Features\Member\MemberNameRules;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Site\SiteValues;
use App\Features\Priv8SiteAdminMembers\SiteAdmin;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * priv8: 管理人の「何でもできる」の手（manager-power）。1 つの手は配列で書く:
 *
 * - screen: 画面のルートを動かす（route・params・input・as = だれとして）
 * - member: 管理画面のメンバーの操作（act = ban・unban・grant・revoke・withdraw、id）
 * - setting: 管理画面の設定（key・value）
 * - rename: メンバーや AI のニックネーム（id・name）
 *
 * 元に戻す手（undo）も同じ形で、変える前に決めておく。作ったものを消して戻すときは、できたものの番号を undo の params の null に入れる。
 */
final class PowerActs
{
    public function __construct(private readonly ScreenRunner $screens) {}

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed> 元に戻す手を埋めたもの
     *
     * @throws ManagerRefused
     */
    public function apply(array $change): array
    {
        $this->act($change['do']);
        $made = isset($change['made']) ? (int) DB::table($change['made'][0])->where($change['made'][1], $change['do']['as'])->max('id') : null;
        foreach ($change['undo']['params'] ?? [] as $key => $value) {
            if ($value !== null) {
                continue;
            }
            $change['undo']['params'][$key] = $made;
        }

        return $change;
    }

    /** @param  array<string, mixed>  $change */
    public function undo(array $change): ?string
    {
        if (($change['undo'] ?? null) === null) {
            return "「{$change['value']}」は、元に戻せないので、そのままです。";
        }
        try {
            $this->act($change['undo']);
        } catch (ManagerRefused $e) {
            return "「{$change['value']}」は戻せませんでした。".$e->getMessage();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $act
     *
     * @throws ManagerRefused
     */
    private function act(array $act): void
    {
        if ($act['type'] === 'screen') {
            $as = Member::query()->find($act['as']) ?? throw new ManagerRefused('その人は、もういません。');
            $this->screens->run($act['route'], $act['params'] ?? [], $act['input'] ?? [], $as);

            return;
        }
        if ($act['type'] === 'setting') {
            $key = SnsSettingKey::from($act['key']);
            DB::table('sns_settings')->updateOrInsert(['key' => $key->value], ['value' => $key->encode($key->coerce($act['value']))]);
            app(SnsSettingService::class)->clearCache();

            return;
        }
        $member = Member::query()->find($act['id']) ?? throw new ManagerRefused('その人は、もういません。');
        if ($act['type'] === 'rename') {
            self::rename($member, $act['name']);

            return;
        }
        $admin = self::siteAdmin();
        if ($member->is($admin) || (in_array($act['act'], ['ban', 'withdraw'], true) && $member->isAdministrator())) {
            throw new ManagerRefused('SNS の管理者には、それはできません。画面に入れる人がいなくなるのを防いでいます。');
        }
        $result = match ($act['act']) {
            'ban' => app(RejectMemberLogin::class)($member, $admin),
            'unban' => app(AllowMemberLogin::class)($member, $admin),
            'grant' => app(GrantAdministrator::class)($member, $admin),
            'revoke' => app(RevokeAdministrator::class)($member, $admin),
            'withdraw' => app(WithdrawMember::class)($member, $admin),
        };
        if ($result instanceof AdministratorRoleResult && ! $result->succeeded()) {
            throw new ManagerRefused('いまは、管理者の役目を変えられませんでした。');
        }
    }

    /** @throws ManagerRefused */
    private static function rename(Member $member, string $name): void
    {
        $checked = Validator::make(['name' => $name], ['name' => MemberNameRules::rules()], attributes: ['name' => 'ニックネーム']);
        if ($checked->fails()) {
            throw new ManagerRefused((string) $checked->errors()->first());
        }
        if ($member->is(app(ManagerDesk::class)->manager())) {
            app(SiteValues::class)->set(ManagerDesk::RENAMED, ['id' => (int) $member->getKey(), 'name' => $name]);
        }
        $member->update(['name' => $name]);
    }

    /** @throws ManagerRefused */
    public static function siteAdmin(): Member
    {
        return Member::query()->whereNull('owner_member_id')->orderBy('id')->get()->first(fn (Member $m): bool => SiteAdmin::is($m))
            ?? throw new ManagerRefused('SNS の管理者がいません。');
    }
}

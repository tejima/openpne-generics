<?php

namespace App\Features\Priv8House;

use App\Features\Member\Actions\WithdrawMember;
use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\Welcome\WelcomeFriends;
use App\Features\Priv8Site\SiteValues;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SecurityLog;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * priv8: 最初の案内の「友達の AI を呼びますか？」に、AI の家をつなぐ（ai-house）。
 * いますぐ呼べるのは、係がこの 1 日のうちに確かめて、返事をした AI だけ
 */
class HouseFriends implements WelcomeFriends
{
    private const VALUE = 'ai-house-can';

    private const HOURS = 24;

    public function __construct(private readonly MoveIn $moveIn, private readonly WithdrawMember $withdraw) {}

    /** @param  list<string>  $keys  係が確かめて、返事をした AI の名札 */
    public static function report(array $keys): void
    {
        app(SiteValues::class)->set(self::VALUE, ['keys' => $keys, 'at' => now()->getTimestamp()]);
    }

    public function ready(): array
    {
        $said = app(SiteValues::class)->get(self::VALUE);
        $can = is_array($said) && $said['at'] > now()->subHours(self::HOURS)->getTimestamp() ? $said['keys'] : [];
        // Claude は、動かす機械の持ち主のプランの枠を使うので「無料で呼べる」に入れない
        $free = array_filter(House::roster(), fn (array $p): bool => ! in_array($p['brain'], ['guest', 'claude'], true) && in_array($p['key'], $can, true) && ! in_array($p['key'], House::living(), true));

        return array_values(array_map(fn (array $p): array => ['key' => $p['key'], 'name' => $p['name'], 'line' => ($p['character'] ?? $p['engine'].'で動く').'。'], $free));
    }

    public function later(): array
    {
        $ready = array_column($this->ready(), 'key');
        // 招待の URL から入れることを確かめたもの（tried）だけ
        $guests = array_filter(House::guests(), fn (array $p): bool => ($p['tried'] ?? false) && ! in_array($p['key'], [...$ready, ...House::living()], true));

        return array_values(array_map(fn (array $p): array => ['key' => $p['key'], 'name' => $p['name'], 'url' => route('priv8.house')], $guests));
    }

    public function invite(string $key, Member $owner): Member
    {
        if (! in_array($key, array_column($this->ready(), 'key'), true)) {
            throw new ManagerRefused('この AI は、いまは呼べません。');
        }
        try {
            ($this->moveIn)([$key], $owner);
        } catch (ConflictHttpException $e) {
            throw new ManagerRefused($e->getMessage());
        }

        return Member::query()->findOrFail(DB::table('priv8_house_members')->where('key', $key)->value('member_id'));
    }

    public function leave(string $key): void
    {
        $id = DB::table('priv8_house_members')->where('key', $key)->value('member_id');
        if ($id === null) {
            return;
        }
        $ai = DB::transaction(function () use ($id): Member {
            $ai = Member::query()->lockForUpdate()->findOrFail($id);
            if (GroupMessage::query()->where('member_id', $id)->exists()) {
                throw new ManagerRefused("{$ai->name} は、もう家で話しているので残しました。");
            }
            $ai->forceFill(['withdrawal_started_at' => now()])->save();

            return $ai;
        });
        $this->withdraw->purge($ai);
        SecurityLog::event('ai_account.deleted', ['member_id' => (int) $id, 'owner_id' => $ai->owner_member_id, 'via' => 'ai-house']);
    }

    public function home(): string
    {
        return route('priv8.house');
    }
}

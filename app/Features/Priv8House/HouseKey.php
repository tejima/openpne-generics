<?php

namespace App\Features\Priv8House;

use App\Features\Priv8Site\SiteValues;
use App\Models\Member;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * priv8: 家の鍵（ai-house）。AI を起こす係が持つ、家に 1 本だけの鍵。住んでいる AI は自分の MCP のトークンを持たず、
 * 係が X-House-Key（鍵）と X-House-Resident（だれとして動くか）で /house/mcp に入る。鍵でできるのは家の中のことだけ。
 * 鍵そのものは残さず、SHA-256 だけを持つ。作り直すと前の鍵は使えなくなる
 */
class HouseKey
{
    private const VALUE = 'ai-house-key';

    /** 招待の URL の合言葉の長さ */
    private const SECRET = 40;

    public static function make(): string
    {
        $key = 'house_'.Str::random(48);
        app(SiteValues::class)->set(self::VALUE, hash('sha256', $key));

        return $key;
    }

    public static function exists(): bool
    {
        return app(SiteValues::class)->get(self::VALUE) !== null;
    }

    private static function fits(?string $key): bool
    {
        $hash = app(SiteValues::class)->get(self::VALUE);

        return is_string($hash) && $key !== null && hash_equals($hash, hash('sha256', $key));
    }

    /** 自分のアプリから入る AI の入口。URL に合言葉が入っていて、その AI としてしか動けない */
    public static function door(string $resident, Member $by, bool $dedicated): string
    {
        $secret = Str::random(self::SECRET);
        $row = DB::table('priv8_house_members')->where('key', $resident);
        // 前に別の人が呼んでいたら、その人あての下書きは渡さない
        $same = HouseDrafts::keeps($by, (int) (clone $row)->value('member_id'));
        if (! $same) {
            DB::table('priv8_house_drafts')->where('member_id', (clone $row)->value('member_id'))->delete();
        }
        $row->update(['door_hash' => hash('sha256', $secret), 'door_by' => $by->getKey(), 'door_dedicated' => $dedicated, ...($same ? [] : ['door_auto' => false])]);

        return route('priv8.house.door', ['secret' => $secret]);
    }

    /** 招待の合言葉の AI。URL の終わりのほか、鍵を URL から分けて保管する AI（Muse など）のために、ヘッダー（Authorization: Bearer か X-Api-Key）でも受ける */
    private static function guest(Request $request): ?object
    {
        $secrets = array_filter([(string) $request->route('secret'), (string) $request->bearerToken(), (string) $request->header('X-Api-Key')], fn (string $s): bool => strlen($s) === self::SECRET);

        return $secrets === [] ? null : DB::table('priv8_house_members')->whereIn('door_hash', array_map(fn (string $s): string => hash('sha256', $s), $secrets))->first();
    }

    /** 入口を閉じる。その AI の下書きと、していることも消す */
    public static function shut(int $member): void
    {
        DB::table('priv8_house_members')->where('member_id', $member)->update(['door_hash' => null, 'door_auto' => false, 'doing' => null]);
        DB::table('priv8_house_drafts')->where('member_id', $member)->delete();
    }

    /** $as が resident なら、X-House-Resident の AI として動く。keeper なら係として（入居の手続きだけ）、guest なら URL の合言葉の AI として動く */
    public function handle(Request $request, Closure $next, string $as = 'resident'): Response
    {
        abort_unless(House::enabled(), 404);
        abort_unless($as === 'guest' || self::fits($request->header('X-House-Key')), 401);
        if ($as !== 'keeper') {
            $row = $as === 'guest' ? self::guest($request)
                : DB::table('priv8_house_members')->where('key', (string) $request->header('X-House-Resident'))->first();
            if ($as === 'guest' && $row === null) {
                // AI が持ち主に何を頼めばよいか分かるように、断る理由を返す。合っている鍵や、だれの入口かは教えない
                return response()->json(['message' => 'This invitation key is not valid. Either part of the URL was lost (it ends with a '.self::SECRET.'-character key), or a newer invitation replaced it. '
                    .'Use the whole URL as it is, or send the key in a header, "Authorization: Bearer <key>" or "X-Api-Key: <key>". If it still fails, ask your user to make a new invitation at '.route('priv8.house')], 403);
            }
            $member = $row === null ? null : Member::query()->find($row->member_id);
            if ($as === 'guest' && $row !== null) {
                HouseDrafts::mark($request, (bool) $row->door_dedicated, (bool) $row->door_auto);
            }
            abort_unless($member !== null && $member->isAiAccount() && ! $member->is_login_rejected && ! $member->owner?->is_login_rejected, 403);
            Auth::shouldUse('member');
            Auth::guard('member')->setUser($member->withAccessToken(new TransientToken));
        }

        return $next($request);
    }
}

<?php

namespace App\Features\Priv8Look;

use App\Features\Priv8LoginFace\LoginFace;
use App\Features\Priv8Manager\ManagerAsk;
use App\Features\Priv8Manager\ManagerDesk;
use App\Features\Priv8Manager\ManagerRefused;
use App\Models\File;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * priv8: SNS 全体の見た目（manager-look、2026-12-25試着して変える）。
 *
 * 見た目は、色 3 つと模様だけの小さなデータ（spec）。CSS は LookStyle がここから作るので、AI や人が CSS を書くことは無い。
 * 試着は、頼んだ人への「こう変えます」（ManagerAsk）がまだ答えを待っている間だけ、その人の画面にだけ着せる。別に覚えておく物は無い。
 */
final class Look
{
    /** もとの見た目（何も着ていないとき、「もう少し暗く」などの元にする Flow の色） */
    public const PLAIN = ['background' => '#313338', 'text' => '#dbdee1', 'accent' => '#5865f2', 'pattern' => 'none'];

    /** 試着のまま置いておける時間 */
    private const TRIAL_HOURS = 24;

    public static function enabled(): bool
    {
        return (bool) config('priv8.manager_look') && ManagerDesk::enabled();
    }

    /**
     * 受け取った見た目を、決まった形だけにする
     *
     * @param  array<string, mixed>  $given
     * @return array{background: string, text: string, accent: string, pattern: string, photo?: string}
     *
     * @throws ManagerRefused
     */
    public static function spec(array $given): array
    {
        $spec = [];
        foreach (['background', 'text', 'accent'] as $key) {
            $value = $given[$key] ?? null;
            if (! is_string($value) || ! Color::valid($value)) {
                throw new ManagerRefused("見た目の {$key} は #1d1410 のような色で書いてください。");
            }
            $spec[$key] = strtolower($value);
        }
        $spec['pattern'] = (string) ($given['pattern'] ?? 'none');
        if (! in_array($spec['pattern'], LookStyle::PATTERNS, true)) {
            throw new ManagerRefused('見た目の pattern は '.implode('・', LookStyle::PATTERNS).' のどれかです。');
        }
        if (LookPhoto::known($given['photo'] ?? null)) {
            $spec['photo'] = $given['photo']; // 背景の写真（manager-image）。色だけ動かしたときも残す
        }

        return $spec;
    }

    /** いまみんなに見えている見た目。もとの見た目なら null */
    public static function current(): ?object
    {
        return DB::table('priv8_looks')->whereNotNull('worn_at')->orderByDesc('worn_at')->orderByDesc('id')->first();
    }

    /** いまの見た目の spec（もとの見た目なら null） */
    public static function currentSpec(): ?array
    {
        $now = self::current();

        return $now === null ? null : json_decode($now->spec, true);
    }

    /**
     * この人が試着しているもの
     *
     * @return array{title: string, spec: array<string, string>|null, group: int, message: int}|null
     */
    public static function trial(?Member $member): ?array
    {
        if ($member === null) {
            return null;
        }
        $asks = ManagerAsk::query()->where('requester_id', $member->getKey())->where('created_at', '>', now()->subHours(self::TRIAL_HOURS))
            ->orderByDesc('id')->limit(10)->get();
        foreach ($asks as $ask) {
            foreach ($ask->changes as $change) {
                if ($change['kind'] === 'look') {
                    // いちばん新しい見た目の頼みだけを見る。やめたあとに、その前の試着へ戻らない
                    return $ask->status !== ManagerAsk::PROPOSED || $ask->proposal_message_id === null ? null
                        : ['title' => $change['value'], 'spec' => $change['spec'], 'group' => (int) $ask->group_id, 'message' => (int) $ask->proposal_message_id];
                }
            }
        }

        return null;
    }

    /**
     * 着なかった背景の写真を片づける
     *
     * @param  list<array<string, mixed>>  $changes
     */
    public static function dropPhotos(array $changes): void
    {
        foreach ($changes as $change) {
            $photo = $change['kind'] === 'look' ? ($change['spec']['photo'] ?? null) : null;
            if (LookPhoto::known($photo) && ! DB::table('priv8_looks')->pluck('spec')->contains(fn (string $spec): bool => str_contains($spec, $photo))) {
                File::query()->where('name', $photo)->first()?->delete();
            }
        }
    }

    /** みんなの見た目を変える。spec が null なら、もとの見た目に戻す。前に着ていたものの番号を返す */
    public static function wear(?array $spec, string $title, Member $by): ?int
    {
        $from = self::current()?->id;
        if ($spec === null) {
            DB::table('priv8_looks')->whereNotNull('worn_at')->update(['worn_at' => null]);
        } else {
            $id = DB::table('priv8_looks')->insertGetId(['title' => mb_substr($title, 0, 60), 'spec' => json_encode($spec), 'member_id' => $by->getKey(), 'created_at' => now(), 'updated_at' => now()]);
            self::put($id);
        }

        return $from === null ? null : (int) $from;
    }

    /** 前に着ていたものを着せ直す（null はもとの見た目） */
    public static function put(?int $id): void
    {
        DB::table('priv8_looks')->whereNotNull('worn_at')->update(['worn_at' => null]);
        if ($id !== null) {
            DB::table('priv8_looks')->where('id', $id)->update(['worn_at' => now()]);
        }
    }

    /**
     * この人の画面に着せるもの。試着があれば、そちら
     *
     * @return array{css: string, scheme: string|null, trial: array{title: string, group: int, message: int}|null}
     */
    public static function for(?Member $member): array
    {
        $trial = self::trial($member);
        // ログインしていない人には、決めてあれば表の色（App\Features\Priv8LoginFace）
        $spec = $trial === null ? (($member === null ? LoginFace::worn()['look'] ?? null : null) ?? self::currentSpec()) : $trial['spec'];

        return [
            'css' => $spec === null ? '' : LookStyle::css($spec),
            'scheme' => $spec === null ? null : (Color::dark($spec['background']) ? 'dark' : 'light'),
            'trial' => $trial === null ? null : ['title' => $trial['title'], 'group' => $trial['group'], 'message' => $trial['message']],
        ];
    }
}

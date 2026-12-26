<?php

namespace App\Features\Priv8House;

use App\Features\Priv8Manager\Reader\ManagerReader;
use App\Models\GroupMessage;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * priv8: 定期実行を引き受けている bot の調子（name-signs、2026-12-27）。
 * bot が SNS に書いた報告だけから見る。最後の報告が ⚠️ か、決めた時間より長く報告が無ければ、困っているとみなす。
 * どの bot のどの仕事を見るかは config/priv8_bots.php（無ければ何も見ない）
 */
final class BotHealth
{
    private const BAD = ['⚠️', '🔥', '❌', '🚨'];

    /** @return array<int, array{hours?: int, reader?: bool, jobs?: array<string, array{hours: int|null, asks?: bool}>}> */
    private static function watched(): array
    {
        return config('priv8_bots', [])[(string) parse_url((string) config('app.url'), PHP_URL_HOST)] ?? [];
    }

    /** @return list<int> 見ている bot */
    public static function ids(): array
    {
        return array_keys(self::watched());
    }

    /** 画面は数秒ごとに読むので、1 分は同じものを返す */
    public static function seen(): array
    {
        return Cache::remember('priv8:bot-health', 60, self::all(...));
    }

    /** @return list<array{id: int, name: string, jobs: list<array{name: string, ok: bool, at: string|null, note: string}>}> */
    public static function all(): array
    {
        $members = Member::query()->whereKey(self::ids())->get()->keyBy('id');
        $bots = [];
        foreach (self::watched() as $id => $bot) {
            if (! $members->has($id)) {
                continue;
            }
            $jobs = [];
            foreach ($bot['jobs'] ?? [] as $job => $rule) {
                $jobs[] = self::job($id, $job, $rule);
            }
            if (isset($bot['hours'])) {
                $last = GroupMessage::query()->where('member_id', $id)->latest('id')->first();
                $late = self::late($last, $bot['hours']);
                $jobs[] = ['name' => '書き込み', 'ok' => $late === null, 'at' => self::at($last), 'note' => $late ?? '動いています'];
            }
            if ($bot['reader'] ?? false) {
                $alive = ManagerReader::alive();
                $jobs[] = ['name' => '考える AI', 'ok' => $alive, 'at' => null, 'note' => $alive ? '動いています' : '動いていません'];
            }
            $bots[] = ['id' => $id, 'name' => (string) $members[$id]->name, 'jobs' => $jobs];
        }

        return $bots;
    }

    /**
     * 調子のグループに入れるための形（HouseHealth::all と同じ）
     *
     * @return array<int, array{ok: bool, why: string|null}>
     */
    public static function signs(): array
    {
        $signs = [];
        foreach (self::all() as $bot) {
            $bad = array_filter($bot['jobs'], fn (array $j): bool => ! $j['ok']);
            $signs[$bot['id']] = ['ok' => $bad === [], 'why' => $bad === [] ? null : implode('、', array_column($bad, 'name'))];
        }

        return $signs;
    }

    /**
     * @param  array{hours: int|null, asks?: bool}  $rule
     * @return array{name: string, ok: bool, at: string|null, note: string}
     */
    private static function job(int $bot, string $job, array $rule): array
    {
        // 見出しのあとは「:」か「：」
        $last = GroupMessage::query()->where('member_id', $bot)
            ->where(function ($q) use ($job): void {
                foreach ([':', '：'] as $colon) {
                    $q->orWhere('body', 'like', "% {$job}{$colon}%");
                }
            })
            ->latest('id')->first();
        $late = self::late($last, $rule['hours']);
        $body = (string) $last?->body;
        $bad = ! ($rule['asks'] ?? false) && Str::startsWith($body, self::BAD);

        return [
            'name' => $job, 'ok' => $late === null && ! $bad, 'at' => self::at($last),
            'note' => $late ?? Str::limit(Str::squish(preg_split('/[:：]/u', $body, 2)[1] ?? ''), 100),
        ];
    }

    private static function late(?GroupMessage $last, ?int $hours): ?string
    {
        if ($last === null) {
            return $hours === null ? null : '報告がまだありません';
        }
        $gone = (int) CarbonImmutable::instance($last->created_at)->diffInHours(now());

        return $hours === null || $gone < $hours ? null : ($gone < 48 ? "{$gone} 時間" : intdiv($gone, 24).' 日').'、報告がありません';
    }

    private static function at(?GroupMessage $last): ?string
    {
        return $last === null ? null : CarbonImmutable::instance($last->created_at)->toIso8601String();
    }
}

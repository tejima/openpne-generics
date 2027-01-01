<?php

namespace App\Features\Priv8Lunch;

/**
 * くじの引き方。何度も引いて、最近いっしょに食べた人がいちばん重ならない組を採る。だれも（オーナーも AI も）結果を選べない。
 * 部署や役職は見ない。見ているものは、画面に書いてあるものだけ（LunchDraw を変えたら、画面の「くじの引き方」も変える）
 */
final class LunchDraw
{
    public const TRIES = 300;

    /** 1 組のめやす。3〜5 人になる */
    private const SIZE = 4;

    /**
     * @param  list<int>  $people
     * @param  array<string, int>  $past  "小さい番号-大きい番号" => 最近いっしょだった重み
     * @param  list<string>  $apart  できるだけ同じ組にしない 2 人（ブロックの間柄）
     * @return list<list<int>>
     */
    public static function parties(array $people, array $past = [], array $apart = []): array
    {
        $weights = $past;
        foreach ($apart as $pair) {
            $weights[$pair] = ($weights[$pair] ?? 0) + 10_000;
        }
        $best = [];
        $least = PHP_INT_MAX;
        for ($try = 0; $try < self::TRIES && $least > 0; $try++) {
            $parties = self::deal($people);
            $sum = array_sum(array_map(fn (array $party): int => self::weigh($party, $weights), $parties));
            if ($sum < $least) {
                [$best, $least] = [$parties, $sum];
            }
        }

        return $best;
    }

    public static function pair(int $a, int $b): string
    {
        return min($a, $b).'-'.max($a, $b);
    }

    /**
     * よく切って、同じ人数ずつ配る
     *
     * @param  list<int>  $people
     * @return list<list<int>>
     */
    private static function deal(array $people): array
    {
        for ($i = count($people) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$people[$i], $people[$j]] = [$people[$j], $people[$i]];
        }
        $parties = array_fill(0, max(1, (int) round(count($people) / self::SIZE)), []);
        foreach ($people as $i => $person) {
            $parties[$i % count($parties)][] = $person;
        }

        return $parties;
    }

    /**
     * @param  list<int>  $party
     * @param  array<string, int>  $weights
     */
    private static function weigh(array $party, array $weights): int
    {
        $sum = 0;
        foreach ($party as $i => $a) {
            foreach (array_slice($party, $i + 1) as $b) {
                $sum += $weights[self::pair($a, $b)] ?? 0;
            }
        }

        return $sum;
    }
}

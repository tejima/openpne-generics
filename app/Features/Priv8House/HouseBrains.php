<?php

namespace App\Features\Priv8House;

use App\Features\Priv8Site\SiteValues;
use App\Outbound\HouseBrainApi;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * priv8: 住んでいる AI の頭（ai-house）。どの AI をサーバーから起こせるか、その API の鍵、起こした記録を持つ。
 * 鍵は SNS の管理者が /house で入れ、暗号にして置く。画面にもログにも出さない
 */
final class HouseBrains
{
    private const KEYS = 'ai-house-brain-keys';

    private const RECORD = 'ai-house-wakes';

    /** 1 日に頭を使ってよい回数。無料の枠の小さい AI は、名簿の perDay で決める */
    private const PER_DAY = 100;

    /**
     * サーバーから起こせる AI。claude は動かす機械のログインが要り、opencode は CLI が要るので入らない
     *
     * @return array<string, array{name: string, base: string, models: list<string>, needsKey: bool, perDay: int, voice: string|null}>
     */
    public static function all(): array
    {
        $brains = [];
        foreach (House::roster() as $key => $p) {
            if ($p['brain'] === 'api' || $p['brain'] === 'kilo') {
                $kilo = $p['brain'] === 'kilo';
                $brains[$key] = [
                    'name' => $p['name'], 'base' => $kilo ? HouseBrainApi::KILO : $p['base'], 'needsKey' => ! $kilo,
                    'models' => $kilo ? [substr($p['model'], strlen('kilo/'))] : [$p['model'], ...($p['spare'] ?? [])],
                    'perDay' => $p['perDay'] ?? self::PER_DAY, 'voice' => $p['voice'] ?? null,
                ];
            }
        }

        return $brains;
    }

    public static function setKey(string $resident, ?string $secret): void
    {
        $keys = self::keys();
        unset($keys[$resident]);
        if ($secret !== null) {
            $keys[$resident] = ['secret' => Crypt::encryptString($secret), 'at' => now()->getTimestamp()];
        }
        app(SiteValues::class)->set(self::KEYS, $keys === [] ? null : $keys);
    }

    public static function key(string $resident): ?string
    {
        try {
            return isset(self::keys()[$resident]) ? Crypt::decryptString(self::keys()[$resident]['secret']) : null;
        } catch (DecryptException) {
            return null;
        }
    }

    /** 鍵を入れた時刻（無ければ 0） */
    public static function keyedAt(string $resident): int
    {
        return self::keys()[$resident]['at'] ?? 0;
    }

    /** @return array<string, array{secret: string, at: int}> */
    private static function keys(): array
    {
        return app(SiteValues::class)->get(self::KEYS) ?? [];
    }

    /** @return array{heard?: int, who?: array<string, array{due: int, at: int, fails: int, day: string, used: int, note: string|null}>} */
    public static function record(): array
    {
        return app(SiteValues::class)->get(self::RECORD) ?? [];
    }

    /** @param  array{heard?: int, who?: array<string, array{due: int, at: int, fails: int, day: string, used: int, note: string|null}>}  $record */
    public static function keep(array $record): void
    {
        app(SiteValues::class)->set(self::RECORD, $record);
    }

    /** @return list<array{key: string, name: string, needsKey: bool, hasKey: bool, at: string|null, note: string|null}> 画面に見せるもの。鍵は出さない */
    public static function seen(): array
    {
        $who = self::record()['who'] ?? [];
        $living = House::living();
        $seen = [];
        foreach (self::all() as $key => $p) {
            if (in_array($key, $living, true)) {
                $at = $who[$key]['at'] ?? 0;
                $seen[] = [
                    'key' => $key, 'name' => $p['name'], 'needsKey' => $p['needsKey'], 'hasKey' => self::keyedAt($key) > 0,
                    'at' => $at === 0 ? null : now()->setTimestamp($at)->toIso8601String(), 'note' => $who[$key]['note'] ?? null,
                ];
            }
        }

        return $seen;
    }
}

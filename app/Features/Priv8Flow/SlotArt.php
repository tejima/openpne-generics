<?php

namespace App\Features\Priv8Flow;

use App\Files\SniffedType;
use App\Outbound\SafeHttpFetcher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * priv8: 時間の枠の挿絵（flow-slot-illustration、2026-12-24）。開始の区切りに出す、日付の入らない共通の絵。
 * 日付と題名は画面が絵の上に文字で重ねるので、繰り返しの枠（シリーズ）は同じ絵を使い回す。
 *
 * 絵の出どころは差し替えられる（priv8_flow_slots.art に「出どころ:名前」で持つ）:
 * - bundled: アプリに同梱の絵（public/priv8/slot-art/{名前}.svg）。既定で、外には何も出ない
 * - upload: 運営者（グループの管理者）が上げた画像（png・jpg・webp。SVG は受け付けない）
 * - server: OpenPNE のプロジェクトが用意する挿絵のサーバー。設定 PRIV8_SLOT_ART_SERVER に URL を入れたときだけ使う（既定オフ）。
 *   送るのは題名と種類（同梱の絵の名前を手がかりに）だけで、会話は送らない。返ってきた絵は枠ごとに保存して使い回す
 *
 * 挿絵のサーバーの API（差し込み口。サーバー本体はこのリポジトリでは作らない）:
 *   GET {PRIV8_SLOT_ART_SERVER}/v1/illustrations?title=定例ミーティング&kind=meeting&aspect=3:1&locale=ja
 *   答え 200 で画像のバイト列（png・jpeg・webp、4MB まで）。日付や文字を絵に入れないこと。それ以外の答えは失敗として扱う
 *   外への通信は上流の決まりどおり App\Outbound\SafeHttpFetcher を通す（行き先の検査・内向きの IP の拒否。GET だけなので、
 *   問い合わせは URL の引数で送る）。画像の種類は送られてきた Content-Type を信じず、中身で確かめる（SniffedType）
 */
class SlotArt
{
    /** 同梱の絵（名前 => 画面の呼び名） */
    public const BUNDLED = [
        'meeting' => 'ミーティング',
        'morning' => '朝',
        'evening' => '夕方',
        'meal' => '食事',
        'making' => 'ものづくり',
        'camp' => 'キャンプ',
    ];

    public const DISK = 'local';

    public const DIR = 'priv8-slot-art';

    public const MAX_KB = 4096;

    private const TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public static function serverUrl(): ?string
    {
        $url = Str::trim((string) config('priv8.slot_art_server'));

        return $url === '' ? null : rtrim($url, '/');
    }

    /**
     * 画面に渡す絵の URL（無ければ null）
     */
    public static function url(?string $art, int $groupId, int $slotId): ?string
    {
        [$source, $name] = self::split($art);

        return match ($source) {
            'bundled' => array_key_exists($name, self::BUNDLED) ? '/priv8/slot-art/'.$name.'.svg' : null,
            'upload', 'server' => self::safeName($name) ? '/flow/'.$groupId.'/slots/'.$slotId.'/art?v='.substr(md5($name), 0, 8) : null,
            default => null,
        };
    }

    /** @return array{0: string|null, 1: string} */
    public static function split(?string $art): array
    {
        if ($art === null || ! str_contains($art, ':')) {
            return [null, ''];
        }
        [$source, $name] = explode(':', $art, 2);

        return [$source, $name];
    }

    /** 保存した画像のパス（上げたもの・サーバーから受け取ったもの）。同梱・無しは null */
    public static function storedPath(?string $art): ?string
    {
        [$source, $name] = self::split($art);

        return in_array($source, ['upload', 'server'], true) && self::safeName($name) ? self::DIR.'/'.$name : null;
    }

    public static function bundled(string $name): ?string
    {
        return array_key_exists($name, self::BUNDLED) ? 'bundled:'.$name : null;
    }

    public static function storeUpload(UploadedFile $file, int $slotId): string
    {
        $ext = self::TYPES[(string) SniffedType::ofBytes((string) $file->get())] ?? 'png';
        $name = $slotId.'-'.Str::lower(Str::random(12)).'.'.$ext;
        Storage::disk(self::DISK)->putFileAs(self::DIR, $file, $name);

        return 'upload:'.$name;
    }

    /**
     * 挿絵のサーバーに頼む。題名と種類だけを送り、返ってきた絵を保存する。設定が無い・失敗したら null
     */
    public static function fromServer(string $title, string $kind, int $slotId): ?string
    {
        $base = self::serverUrl();
        if ($base === null) {
            return null;
        }
        $query = http_build_query([
            'title' => mb_substr($title, 0, 80),
            'kind' => array_key_exists($kind, self::BUNDLED) ? $kind : 'other',
            'aspect' => '3:1',
            'locale' => app()->getLocale(),
        ], '', '&', PHP_QUERY_RFC3986);
        try {
            $response = app(SafeHttpFetcher::class)->get($base.'/v1/illustrations?'.$query, self::MAX_KB * 1024 + 1);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        $body = $response->body;
        $type = $body === '' ? null : SniffedType::ofBytes($body);
        if ($response->status !== 200 || $response->truncated || $type === null || ! isset(self::TYPES[$type])) {
            return null;
        }
        $name = $slotId.'-'.Str::lower(Str::random(12)).'.'.self::TYPES[$type];
        Storage::disk(self::DISK)->put(self::DIR.'/'.$name, $body);

        return 'server:'.$name;
    }

    /** 保存した名前の拡張子から、返すときの種類（保存する前に中身で確かめてある） */
    public static function contentType(string $path): string
    {
        return array_search(pathinfo($path, PATHINFO_EXTENSION), self::TYPES, true) ?: 'application/octet-stream';
    }

    /** 前の絵を差し替えたら、保存していた画像を消す。終わった巻（SlotVolumes）がまだ使っている絵は残す */
    public static function forget(?string $art): void
    {
        $path = self::storedPath($art);
        if ($path !== null && ! SlotVolumes::uses($art)) {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    private static function safeName(string $name): bool
    {
        return preg_match('/^[0-9]+-[a-z0-9]{12}\.(png|jpg|webp)$/', $name) === 1;
    }
}

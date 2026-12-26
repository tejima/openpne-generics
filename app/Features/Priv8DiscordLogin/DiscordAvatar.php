<?php

namespace App\Features\Priv8DiscordLogin;

use App\Features\Member\Actions\SetAvatar;
use App\Models\Member;
use App\Outbound\SafeHttpFetcher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * priv8: Discord のアイコン（サーバーでのアイコンがあればそれ、無ければアカウントのアイコン）を、写真の無いメンバーの写真にする。
 * 自分で写真を決めた人のものは上書きしない。取れなくてもログイン・登録は止めない。
 */
class DiscordAvatar
{
    private const MAX_BYTES = 4 * 1024 * 1024;

    public function __construct(private readonly SetAvatar $setAvatar, private readonly SafeHttpFetcher $fetcher) {}

    public function copyIfMissing(Member $member, ?string $url): void
    {
        if ($url === null || $member->avatar()->exists()) {
            return;
        }

        $tmp = null;
        try {
            // 上流の外向きの口（行き先を確かめ、接続を固定する）を通す
            $res = $this->fetcher->get($url, self::MAX_BYTES + 1);
            $type = strtolower($res->contentType);
            $body = $res->body;
            if ($res->status !== 200 || $res->truncated || ! str_starts_with($type, 'image/') || $body === '' || strlen($body) > self::MAX_BYTES) {
                return;
            }
            $ext = match (true) {
                str_contains($type, 'png') => 'png',
                str_contains($type, 'gif') => 'gif',
                str_contains($type, 'webp') => 'webp',
                default => 'jpg',
            };
            $tmp = tempnam(sys_get_temp_dir(), 'priv8-discord-');
            file_put_contents($tmp, $body);
            ($this->setAvatar)($member, new UploadedFile($tmp, "discord.$ext", $type, null, true));
        } catch (Throwable $e) {
            Log::warning('priv8 discord avatar: '.$e->getMessage());
        } finally {
            if ($tmp !== null && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** サーバーでのアイコン（guild member の avatar）を先に、無ければアカウントのアイコン。どちらも無ければ null */
    public static function url(string $guildId, string $userId, ?string $guildAvatar, ?string $userAvatar): ?string
    {
        if ($guildAvatar) {
            return "https://cdn.discordapp.com/guilds/$guildId/users/$userId/avatars/$guildAvatar.png?size=512";
        }

        return $userAvatar ? "https://cdn.discordapp.com/avatars/$userId/$userAvatar.png?size=512" : null;
    }
}

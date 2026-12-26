<?php

namespace App\Features\Priv8HqWebhook;

/**
 * priv8: Flow の投稿を HQ（SNS の外にある、運営者の受け口）にすぐ知らせる webhook の設定と署名。
 * 送るのはグループ id・メッセージ id・書いた人の id だけで、本文は送らない。HQ はこれを合図に MCP で読みに来る。
 */
final class HqWebhook
{
    public const EVENT = 'group_message.posted';

    public static function enabled(): bool
    {
        return self::url() !== '' && self::secret() !== '' && self::groups() !== [];
    }

    public static function watches(int $groupId): bool
    {
        return self::enabled() && in_array($groupId, self::groups(), true);
    }

    public static function url(): string
    {
        return (string) config('priv8.hq_webhook.url', '');
    }

    /** @return list<int> */
    public static function groups(): array
    {
        return array_values(array_map('intval', (array) config('priv8.hq_webhook.groups', [])));
    }

    /** 署名: v1=hex(HMAC-SHA256(秘密, "{時刻}.{送る本文そのもの}")) */
    public static function signature(int $timestamp, string $body, ?string $secret = null): string
    {
        return 'v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret ?? self::secret());
    }

    private static function secret(): string
    {
        return (string) config('priv8.hq_webhook.secret', '');
    }
}

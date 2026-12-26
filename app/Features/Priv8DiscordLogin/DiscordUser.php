<?php

namespace App\Features\Priv8DiscordLogin;

/** priv8: Discord から受け取った、ログインに使う本人の情報 */
final readonly class DiscordUser
{
    /** @param  list<string>  $roles  サーバーでのロールの ID */
    public function __construct(
        public string $id,
        public string $username,
        public string $displayName,
        public ?string $email,
        public bool $emailVerified,
        public bool $inGuild,
        public array $roles,
        public ?string $avatarUrl = null,
    ) {}
}

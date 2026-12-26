<?php

namespace App\Features\Priv8DiscordLogin;

use App\Outbound\DiscordApi;
use App\Outbound\OutboundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * priv8: Discord の OAuth2（認可コード）。
 * サーバーへの参加とロールは /users/@me/guilds/{guild}/member で確かめる（Wiki の authz_callback と同じ）。
 */
class DiscordClient
{
    public const SCOPES = 'identify email guilds.members.read';

    public function __construct(private readonly DiscordApi $api) {}

    public static function enabled(): bool
    {
        $c = config('priv8.discord_login');

        return filled($c['client_id'] ?? null) && filled($c['client_secret'] ?? null) && filled($c['guild_id'] ?? null);
    }

    public function authorizeUrl(string $state): string
    {
        return 'https://discord.com/oauth2/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => config('priv8.discord_login.client_id'),
            'scope' => self::SCOPES,
            'state' => $state,
            'redirect_uri' => $this->redirectUri(),
            // 前に許可した人には同意の画面を出さない
            'prompt' => 'none',
        ]);
    }

    public function redirectUri(): string
    {
        return route('priv8.discord.callback');
    }

    /** @throws RuntimeException Discord とのやりとりに失敗した */
    public function user(string $code): DiscordUser
    {
        try {
            [$status, $token] = $this->api->postForm('/oauth2/token', [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $this->redirectUri(),
                'client_id' => (string) config('priv8.discord_login.client_id'),
                'client_secret' => (string) config('priv8.discord_login.client_secret'),
            ]);
            $access = $token['access_token'] ?? null;
            if ($status !== 200 || ! is_string($access)) {
                throw new RuntimeException('token exchange failed: HTTP '.$status);
            }

            [$status, $me] = $this->api->get('/users/@me', $access);
            if ($status !== 200) {
                throw new RuntimeException('users/@me failed: HTTP '.$status);
            }
            // 参加していなければ 404 が返る
            [$status, $member] = $this->api->get('/users/@me/guilds/'.rawurlencode((string) config('priv8.discord_login.guild_id')).'/member', $access);
            $inGuild = $status === 200;
        } catch (OutboundException $e) {
            throw new RuntimeException('could not reach Discord', previous: $e);
        }

        $username = (string) ($me['username'] ?? '');
        $global = $me['global_name'] ?? null;
        $nick = $inGuild ? ($member['nick'] ?? null) : null;
        $email = $me['email'] ?? null;
        $str = fn (array $a, string $k): ?string => is_string($a[$k] ?? null) ? $a[$k] : null;

        return new DiscordUser(
            id: (string) ($me['id'] ?? ''),
            username: $username,
            displayName: Str::limit((string) ($nick ?: $global ?: $username), 60, ''),
            email: is_string($email) ? Str::lower($email) : null,
            emailVerified: (bool) ($me['verified'] ?? false),
            inGuild: $inGuild,
            roles: $inGuild ? array_map('strval', Arr::wrap($member['roles'] ?? [])) : [],
            avatarUrl: DiscordAvatar::url(
                (string) config('priv8.discord_login.guild_id'),
                (string) ($me['id'] ?? ''),
                $inGuild ? $str($member, 'avatar') : null,
                $str($me, 'avatar'),
            ),
        );
    }
}

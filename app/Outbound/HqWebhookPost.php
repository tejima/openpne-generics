<?php

declare(strict_types=1);

namespace App\Outbound;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

/**
 * priv8: Flow の投稿を HQ に知らせる webhook（App\Features\Priv8HqWebhook\SendHqWebhook）が HQ へ POST するための口。
 *
 * SafeHttpFetcher はメンバーが書いた URL を GET するための口で、公開でないアドレス（Tailscale の 100.x）へは出られない。
 * こちらの行き先は運営者が `shared/.env` に書いた PRIV8_HQ_WEBHOOK_URL だけで、呼ぶ側は本文と見出ししか渡せない。
 * 転送に従わず、プロキシ・クッキーを使わず、応答の本文は読まない（状態だけ返す）。SendHqWebhook 以外からは使わない。
 */
final class HqWebhookPost
{
    private readonly ClientInterface $client;

    public function __construct(?ClientInterface $client = null)
    {
        $this->client = $client ?? new Client;
    }

    /**
     * @param  array<string, string>  $headers
     * @return int HTTP の状態
     *
     * @throws OutboundException つながらない・時間切れ
     */
    public function post(string $body, array $headers): int
    {
        $url = (string) config('priv8.hq_webhook.url', '');
        if ($url === '' || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw OutboundException::blocked('HQ webhook URL is not configured');
        }

        try {
            $response = $this->client->request('POST', $url, [
                RequestOptions::BODY => $body,
                RequestOptions::HEADERS => $headers + ['Content-Type' => 'application/json'],
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::PROXY => '',
                RequestOptions::COOKIES => false,
                RequestOptions::VERIFY => true,
                RequestOptions::CONNECT_TIMEOUT => 5,
                RequestOptions::TIMEOUT => 10,
            ]);
        } catch (GuzzleException $e) {
            throw OutboundException::failed('HQ webhook could not be reached: '.$e->getMessage());
        }

        return $response->getStatusCode();
    }
}

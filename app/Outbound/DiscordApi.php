<?php

declare(strict_types=1);

namespace App\Outbound;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

/**
 * priv8: Discord ログイン（App\Features\Priv8DiscordLogin\DiscordClient）が Discord の API と話すための口。
 *
 * SafeHttpFetcher はメンバーが書いた URL を GET するための口で、POST とアクセストークンを持てない。
 * こちらは行き先を `https://discord.com/api/v10` に固定し（パスだけ受け取る）、転送に従わず、
 * プロキシ・クッキーを使わず、TLS の確認を外せず、応答は 1MB まで読む。
 * DiscordClient 以外からは使わない（tests/Feature/Priv8/DiscordLoginTest が確かめる）。
 */
final class DiscordApi
{
    public const BASE = 'https://discord.com/api/v10';

    private const MAX_BYTES = 1024 * 1024;

    private readonly ClientInterface $client;

    public function __construct(?ClientInterface $client = null)
    {
        $this->client = $client ?? new Client;
    }

    /**
     * @param  array<string, string>  $form
     * @return array{int, array<mixed>} HTTP の状態と JSON
     *
     * @throws OutboundException
     */
    public function postForm(string $path, array $form): array
    {
        return $this->send('POST', $path, [RequestOptions::FORM_PARAMS => $form]);
    }

    /**
     * @return array{int, array<mixed>}
     *
     * @throws OutboundException
     */
    public function get(string $path, string $accessToken): array
    {
        return $this->send('GET', $path, [RequestOptions::HEADERS => ['Authorization' => 'Bearer '.$accessToken]]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{int, array<mixed>}
     */
    private function send(string $method, string $path, array $options): array
    {
        if (! str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '//')) {
            throw OutboundException::blocked('Discord API path must be a plain absolute path.');
        }

        try {
            $response = $this->client->request($method, self::BASE.$path, $options + [
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::COOKIES => false,
                RequestOptions::VERIFY => true,
                RequestOptions::PROXY => '',
                RequestOptions::CONNECT_TIMEOUT => 5,
                RequestOptions::TIMEOUT => 10,
            ]);
        } catch (GuzzleException $e) {
            throw OutboundException::failed('Could not reach Discord: '.$e::class);
        }

        $json = json_decode($response->getBody()->read(self::MAX_BYTES), true);

        return [$response->getStatusCode(), is_array($json) ? $json : []];
    }
}

<?php

declare(strict_types=1);

namespace App\Outbound;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

/**
 * priv8: チケット購入（App\Features\Priv8Tickets\Payjp）が Pay.jp の API と話すための口。
 *
 * Discord ログインの口と同じく、行き先を `https://api.pay.jp/v1` に固定し（パスだけ受け取る）、転送に従わず、
 * プロキシ・クッキーを使わず、TLS の確認を外せず、応答は 1MB まで読む。秘密の鍵は Basic 認証で送る。
 * Payjp 以外からは使わない（tests/Feature/Priv8/TicketsTest が確かめる）。
 */
final class PayjpApi
{
    public const BASE = 'https://api.pay.jp/v1';

    private const MAX_BYTES = 1024 * 1024;

    private readonly ClientInterface $client;

    public function __construct(?ClientInterface $client = null)
    {
        $this->client = $client ?? new Client;
    }

    /**
     * @param  array<string, string|int>  $form
     * @param  array<string, string>  $headers
     * @return array{int, array<mixed>} HTTP の状態と JSON
     *
     * @throws OutboundException
     */
    public function postForm(string $path, string $secretKey, array $form, array $headers = []): array
    {
        return $this->send('POST', $path, $secretKey, [RequestOptions::FORM_PARAMS => $form, RequestOptions::HEADERS => $headers]);
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array{int, array<mixed>}
     *
     * @throws OutboundException
     */
    public function get(string $path, string $secretKey, array $query = []): array
    {
        return $this->send('GET', $path, $secretKey, [RequestOptions::QUERY => $query]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{int, array<mixed>}
     */
    private function send(string $method, string $path, string $secretKey, array $options): array
    {
        if (! str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '//')) {
            throw OutboundException::blocked('Pay.jp API path must be a plain absolute path.');
        }

        try {
            $response = $this->client->request($method, self::BASE.$path, $options + [
                RequestOptions::AUTH => [$secretKey, ''],
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::COOKIES => false,
                RequestOptions::VERIFY => true,
                RequestOptions::PROXY => '',
                RequestOptions::CONNECT_TIMEOUT => 5,
                RequestOptions::TIMEOUT => 30,
            ]);
        } catch (GuzzleException $e) {
            throw OutboundException::failed('Could not reach Pay.jp: '.$e::class);
        }

        $json = json_decode($response->getBody()->read(self::MAX_BYTES), true);

        return [$response->getStatusCode(), is_array($json) ? $json : []];
    }
}

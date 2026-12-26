<?php

declare(strict_types=1);

namespace App\Outbound;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

/**
 * priv8: 「AI の家」の係（App\Features\Priv8House\HouseWaker）が、住んでいる AI の頭（OpenAI と同じ形の API）と話すための口。
 *
 * 行き先は下の一覧だけ（名簿の base がここに無ければ断る）。転送に従わず、プロキシ・クッキーを使わず、TLS の確認を外せず、応答は 1MB まで読む。
 * 鍵はヘッダーで送り、例外の文には入れない。HouseWaker 以外からは使わない。
 */
class HouseBrainApi
{
    /** 鍵なしで使える口。Kilo は無料のモデルだけ、鍵なしの利用を認めている（https://kilo.ai/docs/gateway/authentication） */
    public const KILO = 'https://ai-gateway.kilo.ai/api/v1';

    private const BASES = [
        self::KILO,
        'https://generativelanguage.googleapis.com/v1beta/openai',
        'https://api.groq.com/openai/v1',
        'https://openrouter.ai/api/v1',
        'https://api.cohere.ai/compatibility/v1',
    ];

    private const MAX_BYTES = 1024 * 1024;

    private readonly ClientInterface $client;

    public function __construct(?ClientInterface $client = null)
    {
        $this->client = $client ?? new Client;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{int, array<mixed>, string} HTTP の状態と JSON、JSON にする前の頭（断られた理由を見るため）
     *
     * @throws OutboundException
     */
    public function chat(string $base, ?string $key, array $body, float $seconds): array
    {
        if (! in_array($base, self::BASES, true)) {
            throw OutboundException::blocked('This is not an address of a resident AI.');
        }
        try {
            $response = $this->client->request('POST', $base.'/chat/completions', [
                RequestOptions::JSON => $body,
                RequestOptions::HEADERS => ['User-Agent' => 'ai-house/1', ...($key === null ? [] : ['Authorization' => 'Bearer '.$key])],
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::COOKIES => false,
                RequestOptions::VERIFY => true,
                RequestOptions::PROXY => '',
                RequestOptions::CONNECT_TIMEOUT => 5,
                RequestOptions::TIMEOUT => max(1.0, $seconds),
            ]);
        } catch (GuzzleException $e) {
            throw OutboundException::failed('Could not reach the AI: '.$e::class);
        }
        $text = $response->getBody()->read(self::MAX_BYTES);
        $json = json_decode($text, true);

        return [$response->getStatusCode(), is_array($json) ? $json : [], mb_strcut($text, 0, 2000)];
    }
}

<?php

namespace App\Features\Priv8Tickets;

use App\Outbound\OutboundException;
use App\Outbound\PayjpApi;

/**
 * priv8: Pay.jp（https://pay.jp/docs/api/）。画面の payjp.js がカードの番号をトークン（tok_…）に変え、
 * サーバーはそのトークンで支払い（Charge）を作る。カードの番号はこのサーバーを通らない。
 *
 * 鍵は .env の PAYJP_PUBLIC_KEY・PAYJP_SECRET_KEY。どちらか空なら決済を止める（画面は案内を出す）。
 * 本番の鍵（pk_live_・sk_live_）は PAYJP_ALLOW_LIVE=true にしない限り使わない（検証環境で本当の決済をしない）。
 */
class Payjp
{
    public function __construct(private readonly PayjpApi $api) {}

    /** 画面に渡す公開鍵。手元の確認用の偽の決済なら "fake"（画面は Pay.jp の枠の代わりに偽のカード欄を出す）。 */
    public static function publicKey(): ?string
    {
        if (self::fake()) {
            return self::FAKE_PUBLIC_KEY;
        }

        return self::enabled() ? (string) config('priv8.payjp.public_key') : null;
    }

    public const FAKE_PUBLIC_KEY = 'fake';

    /**
     * 手元のブラウザーで通しの確認をするための偽の決済（PAYJP_FAKE=true、APP_ENV=local のときだけ）。
     * Pay.jp には何も送らず、カード番号 4242… なら成功、それ以外は断る（画面が tok_fake_ok / tok_fake_ng を作る）。
     */
    public static function fake(): bool
    {
        return (bool) config('priv8.payjp.fake') && app()->environment('local');
    }

    public static function enabled(): bool
    {
        if (self::fake()) {
            return true;
        }
        $public = (string) config('priv8.payjp.public_key');
        $secret = (string) config('priv8.payjp.secret_key');
        if ($public === '' || $secret === '') {
            return false;
        }
        $live = str_starts_with($public, 'pk_live_') || str_starts_with($secret, 'sk_live_');

        return ! $live || (bool) config('priv8.payjp.allow_live');
    }

    /** 鍵が無いときに画面に出す理由。 */
    public static function disabledReason(): ?string
    {
        if (self::enabled()) {
            return null;
        }
        $public = (string) config('priv8.payjp.public_key');
        $secret = (string) config('priv8.payjp.secret_key');
        if ($public === '' || $secret === '') {
            return 'カード決済の準備ができていません（Pay.jp の鍵が未設定です）。管理者に連絡してください。';
        }

        return 'このサイトでは本番の決済を止めています（テストの鍵だけ使えます）。';
    }

    /** 3D セキュアを使うか（PAYJP_THREE_D_SECURE、既定 on。Pay.jp は本人認証を求める流れになっている）。 */
    public static function threeDSecure(): bool
    {
        return (bool) config('priv8.payjp.three_d_secure', true);
    }

    /**
     * 支払いを作る。同じ注文で二度引かないよう、Idempotency-Key に注文の id を入れる。
     *
     * - paid: 支払いができた（id は ch_…）
     * - tds: 3D セキュアの本人認証を待っている（id の支払いについて、画面で payjp.openThreeDSecureDialog(id) を開き、
     *   終わったら tdsFinish で仕上げる）
     * - failed: 断られた・つながらなかった（message）
     *
     * @return array{status: 'paid'|'tds'|'failed', id?: string, message?: string}
     */
    public function charge(int $amount, string $token, string $idempotencyKey, string $description, array $metadata = []): array
    {
        if (self::fake()) {
            $id = 'ch_fake_'.substr(hash('sha256', $idempotencyKey), 0, 16);

            return match (true) {
                str_starts_with($token, 'tok_fake_ok') => ['status' => 'paid', 'id' => $id],
                str_starts_with($token, 'tok_fake_tds') => ['status' => 'tds', 'id' => $id],
                default => ['status' => 'failed', 'message' => 'カードの決済ができませんでした（偽の決済: カードが断られました）'],
            };
        }
        $form = [
            'amount' => $amount,
            'currency' => 'jpy',
            'card' => $token,
            'capture' => 'true',
            'description' => mb_substr($description, 0, 255),
        ];
        if (self::threeDSecure()) {
            $form['three_d_secure'] = 'true';
        }
        foreach ($metadata as $k => $v) {
            $form["metadata[{$k}]"] = (string) $v;
        }
        try {
            [$status, $body] = $this->api->postForm('/charges', (string) config('priv8.payjp.secret_key'), $form, ['Idempotency-Key' => $idempotencyKey]);
        } catch (OutboundException $e) {
            report($e);

            return ['status' => 'failed', 'message' => '決済サービスにつながりませんでした。時間をおいてもう一度お試しください。'];
        }

        return $this->chargeResult($status, $body);
    }

    /**
     * 3D セキュアの本人認証が終わった支払いを仕上げる（POST /v1/charges/{id}/tds_finish）。
     *
     * @return array{status: 'paid'|'tds'|'failed', id?: string, message?: string}
     */
    public function tdsFinish(string $chargeId): array
    {
        if (self::fake()) {
            return ['status' => 'paid', 'id' => $chargeId];
        }
        if (preg_match('/^ch_\w+$/', $chargeId) !== 1) {
            return ['status' => 'failed', 'message' => '支払いが見つかりません'];
        }
        try {
            [$status, $body] = $this->api->postForm("/charges/{$chargeId}/tds_finish", (string) config('priv8.payjp.secret_key'), []);
        } catch (OutboundException $e) {
            report($e);

            return ['status' => 'failed', 'message' => '決済サービスにつながりませんでした。時間をおいてもう一度お試しください。'];
        }

        return $this->chargeResult($status, $body);
    }

    /**
     * 支払いを全額払い戻す（POST /v1/charges/{id}/refund）。
     *
     * @return array{ok: bool, message?: string}
     */
    public function refund(string $chargeId, string $reason): array
    {
        if (self::fake()) {
            return ['ok' => true];
        }
        if (preg_match('/^ch_\w+$/', $chargeId) !== 1) {
            return ['ok' => false, 'message' => '支払いが見つかりません'];
        }
        try {
            [$status, $body] = $this->api->postForm("/charges/{$chargeId}/refund", (string) config('priv8.payjp.secret_key'), [
                'refund_reason' => mb_substr($reason, 0, 255),
            ], ['Idempotency-Key' => "priv8-ticket-refund-{$chargeId}"]);
        } catch (OutboundException $e) {
            report($e);

            return ['ok' => false, 'message' => '決済サービスにつながりませんでした。時間をおいてもう一度お試しください。'];
        }
        if ($status >= 200 && $status < 300 && ($body['refunded'] ?? false) === true) {
            return ['ok' => true];
        }
        $message = (string) ($body['error']['message'] ?? '');

        return ['ok' => false, 'message' => $message !== '' ? "払い戻しができませんでした（{$message}）" : '払い戻しができませんでした'];
    }

    /**
     * @param  array<mixed>  $body
     * @return array{status: 'paid'|'tds'|'failed', id?: string, message?: string}
     */
    private function chargeResult(int $status, array $body): array
    {
        $ok = $status >= 200 && $status < 300 && is_string($body['id'] ?? null);
        if ($ok && ($body['paid'] ?? false) === true) {
            return ['status' => 'paid', 'id' => $body['id']];
        }
        if ($ok && ($body['three_d_secure_status'] ?? null) === 'unverified') {
            return ['status' => 'tds', 'id' => $body['id']];
        }
        $message = (string) ($body['error']['message'] ?? '');

        return ['status' => 'failed', 'message' => $message !== '' ? "カードの決済ができませんでした（{$message}）" : 'カードの決済ができませんでした'];
    }

    /**
     * 注文の支払いが Pay.jp にできているかを問い合わせる（決済の途中で落ちた注文の後始末）。
     * 頼んだ時刻の前後の支払いを並べ、metadata の order_id が合う支払い済みのものを探す。
     * できていれば ch_…、無ければ ''、問い合わせられなければ null。
     */
    public function findPaidCharge(int $orderId, \DateTimeInterface $attemptedAt): ?string
    {
        if (self::fake()) {
            return '';
        }
        try {
            [$status, $body] = $this->api->get('/charges', (string) config('priv8.payjp.secret_key'), [
                'since' => $attemptedAt->getTimestamp() - 300,
                'until' => $attemptedAt->getTimestamp() + 900,
                'limit' => 100,
            ]);
        } catch (OutboundException $e) {
            report($e);

            return null;
        }
        if ($status < 200 || $status >= 300 || ! is_array($body['data'] ?? null)) {
            return null;
        }
        foreach ($body['data'] as $charge) {
            if (is_array($charge) && (string) ($charge['metadata']['order_id'] ?? '') === (string) $orderId
                && ($charge['paid'] ?? false) === true && ($charge['refunded'] ?? false) !== true && is_string($charge['id'] ?? null)) {
                return $charge['id'];
            }
        }

        return '';
    }
}

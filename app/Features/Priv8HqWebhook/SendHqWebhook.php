<?php

namespace App\Features\Priv8HqWebhook;

use App\Outbound\HqWebhookPost;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

/**
 * priv8: HQ へ1件送る。キューで送るので、HQ が落ちていても投稿は止まらない。
 * 2xx 以外・つながらないときは、間をあけて最大 5 回まで送り直す（delivery_id は同じ。HQ はそれで重複を捨てる）。
 */
class SendHqWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    public int $timeout = 20;

    public function __construct(
        public readonly string $deliveryId,
        public readonly int $groupId,
        public readonly int $messageId,
        public readonly int $memberId,
    ) {}

    /** @return list<int> 2回目以降の待ち（秒） */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(HqWebhookPost $hq): void
    {
        // 送るまでのあいだに設定が外されたら、送らない
        if (! HqWebhook::watches($this->groupId)) {
            return;
        }

        $body = (string) json_encode([
            'event' => HqWebhook::EVENT,
            'delivery_id' => $this->deliveryId,
            'group_id' => $this->groupId,
            'message_id' => $this->messageId,
            'member_id' => $this->memberId,
        ], JSON_UNESCAPED_SLASHES);
        $timestamp = now()->getTimestamp();

        // つながらない・時間切れは OutboundException のまま投げ、キューが送り直す
        $status = $hq->post($body, [
            'X-Priv8-Event' => HqWebhook::EVENT,
            'X-Priv8-Delivery' => $this->deliveryId,
            'X-Priv8-Timestamp' => (string) $timestamp,
            'X-Priv8-Signature' => HqWebhook::signature($timestamp, $body),
            'User-Agent' => 'priv8-hq-webhook/1',
        ]);

        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('HQ webhook answered '.$status);
        }
    }
}

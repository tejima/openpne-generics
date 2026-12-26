<?php

namespace App\Features\Priv8Tickets\Actions;

use App\Features\Priv8Tickets\TicketEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * priv8: 管理の画面の「保存する」。イベントの設定と券種の並びを丸ごと置き換える。
 * 画面から消えた券種は、売れていれば隠すだけ（買った人のチケットが残るように）、売れていなければ消す。
 * 売れたあとに値段を変えても、売れた分の値段（tickets.price）は変わらない。
 */
class SaveTicketEvent
{
    /** @param  array<string, mixed>  $data  TicketController::save で確かめた値 */
    public function __invoke(TicketEvent $event, array $data): void
    {
        // 画面は日本時間（+09:00 付き）で送る。保存はアプリの時間帯にそろえる（そのまま入れると時差の分ずれる）
        $date = fn ($v) => $v ? Carbon::parse($v)->setTimezone((string) config('app.timezone')) : null;
        $int = fn ($v) => $v === null || $v === '' ? null : (int) $v;

        DB::transaction(function () use ($event, $data, $date, $int) {
            $event->update([
                'title' => Str::trim($data['title']),
                'description' => Str::trim((string) ($data['description'] ?? '')) ?: null,
                'venue' => Str::trim((string) ($data['venue'] ?? '')) ?: null,
                'starts_at' => $date($data['startsAt'] ?? null),
                'ends_at' => $date($data['endsAt'] ?? null),
                'audience' => $data['audience'],
                'max_per_member' => (int) $data['maxPerMember'],
                'agreements' => array_values(array_filter(array_map(fn ($a) => Str::trim((string) $a), $data['agreements'] ?? []), fn ($a) => $a !== '')),
                'refund_policy' => Str::trim((string) ($data['refundPolicy'] ?? '')) ?: null,
            ]);

            $existing = $event->types()->get()->keyBy('id');
            $kept = [];
            foreach (array_values($data['types']) as $i => $t) {
                $attrs = [
                    'name' => Str::trim($t['name']),
                    'description' => Str::trim((string) ($t['description'] ?? '')) ?: null,
                    'price' => (int) $t['price'],
                    'capacity' => $int($t['capacity'] ?? null),
                    'max_per_order' => $int($t['maxPerOrder'] ?? null),
                    'sales_starts_at' => $date($t['salesStartsAt'] ?? null),
                    'sales_ends_at' => $date($t['salesEndsAt'] ?? null),
                    'admission' => (bool) ($t['admission'] ?? true),
                    'hidden' => (bool) ($t['hidden'] ?? false),
                    'sort' => $i,
                ];
                $id = (int) ($t['id'] ?? 0);
                if ($id > 0 && $existing->has($id)) {
                    $existing[$id]->update($attrs);
                    $kept[] = $id;
                } else {
                    $kept[] = (int) $event->types()->create($attrs)->id;
                }
            }
            foreach ($existing as $id => $type) {
                if (in_array((int) $id, $kept, true)) {
                    continue;
                }
                $type->tickets()->exists() ? $type->update(['hidden' => true]) : $type->delete();
            }
        });
    }
}

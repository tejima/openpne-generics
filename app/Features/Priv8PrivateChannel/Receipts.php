<?php

namespace App\Features\Priv8PrivateChannel;

use App\Models\GroupMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** priv8: 通知の控えの書き込み（KeepReceipt）を、画面と MCP に渡す形。控えは書いた人がいないので、書いた人のいる書き込みでは何も読まない */
final class Receipts
{
    /** @var array<int, object|null> 一覧を出す前にまとめて読んだ分。読んだら外す */
    private static array $preloaded = [];

    /** @param  Collection<int, GroupMessage>  $messages */
    public static function preload(Collection $messages): void
    {
        $ids = $messages->whereNull('member_id')->map(fn (GroupMessage $m) => (int) $m->getKey())->values()->all();
        if ($ids === []) {
            return;
        }
        $rows = DB::table('priv8_private_channel_receipts')->whereIn('group_message_id', $ids)->get()->keyBy('group_message_id');
        foreach ($ids as $id) {
            self::$preloaded[$id] = $rows->get($id);
        }
    }

    /** @return array{receipt?: array{label: string, url: string|null, text: string|null}} 控えでない書き込みには何も足さない */
    public static function of(GroupMessage $message): array
    {
        if ($message->member_id !== null) {
            return [];
        }
        $id = (int) $message->getKey();
        if (array_key_exists($id, self::$preloaded)) {
            $row = self::$preloaded[$id];
            unset(self::$preloaded[$id]);
        } else {
            $row = DB::table('priv8_private_channel_receipts')->where('group_message_id', $id)->first();
        }

        return $row === null ? [] : ['receipt' => ['label' => (string) $row->label, 'url' => $row->url, 'text' => $row->text]];
    }
}

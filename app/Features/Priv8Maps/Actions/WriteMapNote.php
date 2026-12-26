<?php

namespace App\Features\Priv8Maps\Actions;

use App\Features\Priv8Kit\KitMentions;
use App\Features\Priv8Maps\Map;
use App\Features\Priv8Maps\MapAccess;
use App\Features\Priv8Maps\MapNote;
use App\Features\Priv8Maps\MapNoteNotice;
use App\Models\Member;
use Illuminate\Support\Str;

/**
 * priv8: 付箋を貼る・返信する（画面の MapNoteController と MCP の道具が同じものを使う）。@ の人と、返信なら付箋を貼った人に知らせる。
 * マップを見られるかは、呼ぶ側が先に確かめる。
 */
class WriteMapNote
{
    public function create(Member $member, Map $map, float $lat, float $lng, string $body): MapNote
    {
        $note = MapNote::query()->create([
            'map_id' => $map->id,
            'member_id' => $member->getKey(),
            'lat' => round($lat, 7),
            'lng' => round($lng, 7),
            'body' => Str::trim($body),
        ]);
        $this->mention($member, $map, (int) $note->id, '', (string) $note->body);

        return $note;
    }

    /** 付箋を済みにする・戻す。初めて済みにしたら、貼った人に知らせる */
    public function resolve(Member $member, Map $map, MapNote $note, bool $resolved): MapNote
    {
        $news = $resolved && $note->resolved_at === null;
        $note->resolved_at = $resolved ? now() : null;
        $note->resolved_by = $resolved ? $member->getKey() : null;
        $note->save();
        $note->unsetRelation('resolver');
        if ($news) {
            MapNoteNotice::resolved($member, $map, $note);
        }

        return $note;
    }

    public function reply(Member $member, Map $map, MapNote $note, string $body): void
    {
        $note->replies()->create(['member_id' => $member->getKey(), 'body' => Str::trim($body)]);
        $this->mention($member, $map, (int) $note->id, '', Str::trim($body));
        // 返信の中で @ された人には、@ の通知が届くので重ねない
        if (! in_array((int) $note->member_id, KitMentions::inPlainText($body), true)) {
            MapNoteNotice::replied($member, $map, $note, $body);
        }
        $note->unsetRelation('replies');
    }

    /** priv8 SNS ツールキット: 付箋の本文で新しく「@名前」と書いた人に知らせる（マップを見られる人だけ） */
    public function mention(Member $author, Map $map, int $noteId, string $before, string $after): void
    {
        KitMentions::notify(
            $author, KitMentions::inPlainText($before), KitMentions::inPlainText($after), 'map', (string) $map->title,
            '/map/'.$map->id.'?note='.$noteId, $after, fn (Member $m) => MapAccess::canView($m, $map),
        );
    }
}

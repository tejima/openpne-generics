<?php

namespace App\Features\Priv8Manager\Site;

use App\Features\Priv8Manager\ManagerRefused;
use App\Features\Priv8Manager\ManagerRoom;
use App\Features\Priv8Manager\Power\PowerReader;
use App\Features\Priv8PrivateChannel\PrivateChannels;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\GroupMessageImage;
use App\Models\Member;

/** priv8: 「ここのアイコンをこの画像にして」を読む（manager-image）。画像は、頼みの書き込み・返信先・頼んだ人が少し前に貼ったものの順に探す */
final class PictureReader
{
    /** 貼ってから頼むまでの分数 */
    private const RECENT_MINUTES = 60;

    public const WHICH = 'どの画像にしますか。この書き込みへの返信で、画像を貼ってください。';

    public function __construct(private readonly PictureChanges $pictures) {}

    /**
     * @return array<string, mixed>|null 画像の頼みでなければ null
     *
     * @throws ManagerRefused
     */
    public function read(string $text, Group $group, Member $by, Member $manager, GroupMessage $message): ?array
    {
        $plain = (string) preg_replace('/[「『"“][^」』"”]*[」』"”]/u', '「」', $text);
        if (($room = PowerReader::room($text)) !== null) {
            $plain = str_replace((string) $room->name, '', $plain); // 「写真グループ」の「写真」は、画像のことではない
        }
        $remove = preg_match('/外して|はずして|消して|けして|なくして|取って|とって/u', $plain) === 1;
        $attached = $this->images($message) !== [];
        $about = $attached || preg_match('/画像|写真|ファビコン|favicon|ロゴ|こんな|(?<!こ)この(絵|アイコン)|これ(に|を)/ui', $plain) === 1;
        if (! $about || preg_match('/日記|トピック|イベント|タイムライン|名前|ニックネーム|説明|カテゴリ|メッセージ|見せて|探して|教えて/u', $plain) === 1
            || (! $remove && preg_match('/(変え|かえ|替え|差し替|して|しよう|したい|使って|設定|お願い|に$)/u', $plain) !== 1)) {
            return null;
        }
        $target = $this->target($text, $plain, $group, $by, $manager);
        if ($target === null) {
            return null;
        }

        $change = ['kind' => 'image', 'place' => $target[0], 'id' => $target[1]];
        if (ManagerRoom::aimless($group, [$change])) {
            throw new ManagerRefused(ManagerRoom::WHICH); // どの画像かより先に、どのグループかを聞く
        }

        return $this->pictures->change($target[0], $target[1], $remove ? null : ($this->source($message, $by) ?? throw new ManagerRefused(self::WHICH)));
    }

    /** @return array{string, int|null}|null 場所と番号 */
    private function target(string $text, string $plain, Group $group, Member $by, Member $manager): ?array
    {
        $wide = preg_match('/カバー|ヘッダー|上の(写真|画像)/u', $plain) === 1;
        if (preg_match('/ファビコン|favicon|タブの/ui', $plain) === 1) {
            return ['favicon', null];
        }
        if (preg_match('/ログイン/u', $plain) === 1) {
            return ['login', null];
        }
        if (preg_match('/ロゴ|(SNS|サイト)(全体)?の(アイコン|マーク)/ui', $plain) === 1) {
            return ['logo', null];
        }
        if (preg_match('/背景|壁紙/u', $plain) === 1) {
            return ['background', null];
        }
        // 「〇〇グループのアイコン」と名前で言われたグループ。人の名前より先に見る
        if (preg_match('/グループ|チャンネル|部屋/u', $plain) === 1 || str_contains($plain, '「」')) {
            $named = PowerReader::room($text) ?? $this->named($text);
            if ($named !== null) {
                return [$wide ? 'cover' : 'group', (int) $named->getKey()];
            }
            if (str_contains($plain, '「」')) {
                throw new ManagerRefused('そのグループが見つかりませんでした。表示されている名前のとおりに書いてください。');
            }
        }
        $who = match (true) {
            preg_match('/管理人|あなた|きみ|君の/u', $plain) === 1 => $manager,
            preg_match('/(わたし|私|僕|ぼく|俺|おれ|自分)の/u', $plain) === 1 => $by,
            default => PowerReader::named($plain),
        };
        if ($who !== null) {
            return [$wide ? 'member_cover' : 'avatar', (int) $who->getKey()];
        }

        return $wide || preg_match('/アイコン|ここ|この(グループ|チャンネル|部屋)/u', $plain) === 1 ? [$wide ? 'cover' : 'group', (int) $group->getKey()] : null;
    }

    /** 「〇〇の絵にして」「絵を描いて」。画像が貼ってあれば、その画像のこととみる */
    public static function drawing(string $text, GroupMessage $message): bool
    {
        $plain = (string) preg_replace('/[「『"“][^」』"”]*[」』"”]/u', '「」', $text);

        return self::images($message) === [] && preg_match('/日記|トピック|メッセージ/u', $plain) !== 1
            && preg_match('/描(い|き|け)|イラスト|(?<![こそあ]の)(?<!この)絵(に(して|変え|かえ|しよう)|を(作|つく|考え|入れ))/u', $plain) === 1;
    }

    private function named(string $text): ?Group
    {
        $text = (string) preg_replace('/\s+/u', '', $text);

        return Group::query()->get(['id', 'name'])->filter(fn (Group $g): bool => mb_strlen((string) $g->name) > 1 && str_contains($text, (string) preg_replace('/\s+/u', '', (string) $g->name))
            && ! PrivateChannels::isPrivate((int) $g->getKey()))->sortByDesc(fn (Group $g): int => mb_strlen((string) $g->name))->first();
    }

    private function source(GroupMessage $message, Member $by): ?int
    {
        $replied = $message->in_reply_to_id === null ? null : GroupMessage::query()->where('group_id', $message->group_id)->find($message->in_reply_to_id);
        $before = GroupMessage::query()->where('group_id', $message->group_id)->where('member_id', $by->getKey())->where('id', '<', $message->getKey())
            ->where('created_at', '>', now()->subMinutes(self::RECENT_MINUTES))->whereHas('pictures')->orderByDesc('id')->first();

        return $this->images($message)[0] ?? $this->images($replied)[0] ?? $this->images($before)[0] ?? null;
    }

    /** @return list<int> 書き込みに付いている画像の番号 */
    public static function images(?GroupMessage $message): array
    {
        return $message === null ? [] : $message->pictures()->pluck('file_id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * AI の答え（場所・番号・画像の番号）を、変更の形にする。使えるのは、この会話に貼られた画像だけ
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     *
     * @throws ManagerRefused
     */
    public function answer(array $given, Group $group): array
    {
        $file = isset($given['image']) ? (int) $given['image'] : null;
        if ($file !== null && GroupMessageImage::query()->where('file_id', $file)->whereIn('group_message_id', GroupMessage::query()->where('group_id', $group->getKey())->select('id'))->doesntExist()) {
            throw new ManagerRefused('image は、この会話の images にある番号だけです。無ければ「'.self::WHICH.'」と say で頼んでください。');
        }
        $svg = is_string($given['svg'] ?? null) ? $given['svg'] : null;
        $id = isset($given['id']) ? (int) $given['id'] : (in_array($given['place'] ?? null, ['group', 'cover'], true) ? (int) $group->getKey() : null);

        $place = (string) ($given['place'] ?? '');
        if ($svg === null) {
            return $this->pictures->change($place, $id, $file);
        }
        if (! in_array($place, PictureChanges::PLACES, true)) {
            throw new ManagerRefused('画像の場所が分かりませんでした。');
        }
        if (ManagerRoom::aimless($group, [['kind' => 'image', 'place' => $place, 'id' => $id]])) {
            throw new ManagerRefused(ManagerRoom::WHICH);
        }
        $drawn = $this->pictures->draw($svg, $group);
        $change = $this->pictures->change($place, $id, $drawn);
        if ($change['kind'] !== 'image') {
            PictureChanges::dropDrawings([['drawn' => true, 'file' => $drawn]]); // 背景は、自分の写しを持っている

            return ['value' => '背景をこの絵に（ログインしていない人にも見えます）'] + $change;
        }

        return $change + ['drawn' => true];
    }
}

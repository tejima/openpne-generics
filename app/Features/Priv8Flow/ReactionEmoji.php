<?php

namespace App\Features\Priv8Flow;

use App\Features\Reactions\ReactionVocabulary;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;

/**
 * priv8: リアクションに使える全部の絵文字（priv8-flow-emoji-picker、2026-12-23）。
 * Flow の絵文字の一覧（検索つき）と同じ resources/js/data/priv8-reaction-emoji.json を読む
 * （emojibase-data から作る。Emoji 15.1 まで、肌の色の違いは無し）。
 * 上流の ReactionVocabulary::accepted() がこれを足し、リアクションを付けるときの検査（talkRules）が使う。
 */
final class ReactionEmoji
{
    /** @var list<string>|null */
    private static ?array $all = null;

    /** @return list<string> */
    public static function all(): array
    {
        if (self::$all === null) {
            // 手元のファイルだけを読む（File::json。上流の OutboundEgressBoundaryTest の決まりで file_get_contents は使わない）
            $data = File::json(resource_path('js/data/priv8-reaction-emoji.json'));
            $all = [];
            foreach (is_array($data) ? ($data['groups'] ?? []) : [] as $group) {
                foreach ($group['emoji'] ?? [] as $row) {
                    if (is_string($row[0] ?? null)) {
                        $all[] = $row[0];
                    }
                }
            }
            self::$all = $all;
        }

        return self::$all;
    }

    /**
     * グループのトーク（Flow）だけは、Flow の絵文字の一覧の全部を受け付ける。
     * ほかの画面と MCP は上流の ReactionInput::rules() のまま。
     *
     * @return array<string, mixed>
     */
    public static function talkRules(): array
    {
        return ['emoji' => ['required', 'string', Rule::in(ReactionVocabulary::accepted())]];
    }
}

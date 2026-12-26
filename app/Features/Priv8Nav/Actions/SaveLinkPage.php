<?php

namespace App\Features\Priv8Nav\Actions;

use App\Features\Priv8Nav\LinkPage;
use App\Features\Priv8Nav\LinkPages;
use App\Models\Member;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** priv8: リンク集を書き換える。読んだときの版から進んでいたら断る（先に書いた人の分を消さない） */
final class SaveLinkPage
{
    public function __invoke(Member $member, string $key, string $markdown, int $version): void
    {
        $links = LinkPages::BY_KEY[$key];
        $links::page();
        DB::transaction(function () use ($member, $key, $markdown, $version): void {
            $page = LinkPage::query()->where('system_key', $key)->lockForUpdate()->firstOrFail();
            if ($page->version !== $version) {
                throw ValidationException::withMessages(['body' => 'ほかの人が先に書き換えました。書いたものを控えてから、画面を読み直してください。']);
            }
            $page->fill([
                'content' => LinkPage::encode($markdown),
                'version' => $version + 1,
                'last_edited_by' => $member->getKey(),
                'last_edited_at' => now(),
            ])->save();
        });
        $links::forget();
    }
}

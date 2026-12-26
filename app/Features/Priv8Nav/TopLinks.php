<?php

namespace App\Features\Priv8Nav;

/**
 * priv8: SNS のトップページ（/）に出す「SNSリンク集」。SNS のオーナー（管理者）が、
 * 「SNSリンク集」（system_key = top-links、/priv8/links/top-links）に書いたとおりに並ぶ。書き方はナビの「リンク集」（NavMenu）と同じ:
 *
 *     ## 🏕️ アウトドア              ← 見出しがまとまり（頭の絵文字はアイコン）
 *     - #キャンプと山歩き #釣りクラブ  ← 「#名前」でグループか Stock のページ
 *     - @山田花子                    ← 「@名前」でメンバー
 *     - [はじめに](/stock/はじめに)   ← このサイトの中へのリンク
 */
class TopLinks extends NavMenu
{
    public const SYSTEM_KEY = 'top-links';

    public const TITLE = 'SNSリンク集';

    public const MAX_CATEGORIES = 12;

    public const MAX_LINKS = 30;

    protected const CACHE_KEY = 'priv8:top-links:parsed';

    protected const DEFAULT_ICON = '📌';

    protected const ICON = '🗺️';

    public const STARTER = "> SNS のトップページ（/）に出るリンク集です。見出しがまとまり、「#名前」でグループか Stock のページ、「@名前」でメンバーへのリンクになります。1行に並べて書くと、その順に並びます。このサイトの中へのリンクも使えます。\n\n".
        "## 📌 はじめに\n\n- #自己紹介 #お知らせ\n\n## 🏕️ 遊び\n\n- #キャンプと山歩き";
}

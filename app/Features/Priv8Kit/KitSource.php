<?php

namespace App\Features\Priv8Kit;

use App\Models\Group;
use App\Models\Member;

/**
 * priv8 SNS ツールキット: ジェネリックアプリが SNS に物を出すための口（2026-12-25、kit-fusion）。アプリごとに1つ作り、
 * KitSources::ALL に足すと、リンクのカード（/kit/cards）・グループや人の持ち物（/kit/things）・触れている会話
 * （/kit/refs）のすべてに出る。見られるかは各アプリの *Access に聞き、ここに決まりを書き写さない。
 */
interface KitSource
{
    /** カードの一覧に出す数の上限（1つのアプリにつき） */
    public const LIMIT = 5;

    /** form・map・stock・ticket。priv8_kit_refs に残るので、あとから変えない */
    public function kind(): string;

    /** config/priv8.php の、このアプリの設定がオンか */
    public function enabled(): bool;

    /**
     * サイトの中のパス（復号済み、先頭の / つき）が指す物の id。このアプリの物でなければ null
     */
    public function idOf(string $path): ?int;

    /**
     * 見る人が見られる物のカード。見られない物・無い物は入れない
     *
     * @param  list<int>  $ids
     * @return array<int, KitCard> id → カード
     */
    public function cards(Member $viewer, array $ids): array;

    /**
     * グループの物のうち、見る人が見られるもの（いま動いているものを先に、LIMIT 件まで）
     *
     * @return list<KitCard>
     */
    public function ofGroup(Member $viewer, Group $group): array;

    /**
     * そのメンバーが作った物のうち、見る人が見られるもの（下書きは出さない）。
     * 買ったチケット・答えたアンケートのように、本人しか知らないことは出さない
     *
     * @return list<KitCard>
     */
    public function byMember(Member $viewer, Member $member): array;
}

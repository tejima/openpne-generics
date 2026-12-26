<?php

namespace App\Features\Priv8Manager\Welcome;

use App\Features\Priv8Manager\ManagerRefused;
use App\Models\Member;

/**
 * priv8: 最初の案内（manager-welcome）で呼べる「友達の AI」。会話は WelcomeTour が受け持ち、AI を実際に入れる側がこれを実装して bind する。
 * bind されていないサイトでは、案内はこの段を出さない。
 */
interface WelcomeFriends
{
    /**
     * いますぐ入れられて、まだ入っていない AI（この SNS で本当に返事ができるものだけ。数をそのまま「n 人呼べます」と見せる）
     *
     * @return list<array{key: string, name: string, line: string}>
     */
    public function ready(): array;

    /**
     * 無料の登録やログインを済ませれば、入れられる AI
     *
     * @return list<array{key: string, name: string, url: string}>
     */
    public function later(): array;

    /**
     * 1 人を入れて、そのアカウントを返す（AI を起こすのは待たない）
     *
     * @throws ManagerRefused
     */
    public function invite(string $key, Member $owner): Member;

    /**
     * 「元に戻す」で、出てもらう
     *
     * @throws ManagerRefused 出てもらえないとき
     */
    public function leave(string $key): void;

    /** 友達の AI が暮らす場所の画面 */
    public function home(): ?string;
}

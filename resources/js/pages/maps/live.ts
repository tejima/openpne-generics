/**
 * priv8: 開いているマップに、ほかの人の変更を取り込む（polish-map-live、MapController::live）。
 */

export interface LiveChange {
    who: string | null;
    name: string;
    action: string;
}

const VERB: Record<string, string> = {
    create: 'を置きました',
    place: 'を置きました',
    update: 'を変えました',
    move: 'を動かしました',
    delete: 'を消しました',
    unplace: 'を未配置に戻しました',
    image_add: 'に写真を足しました',
    image_delete: 'の写真を消しました',
};

/** 届いた変更の知らせ（新しいものが先）。「花子さんが 発電機A を動かしました（ほか 2 件）」 */
export function liveToast(recent: LiveChange[]): string | null {
    const first = recent[0];
    if (!first) return null;
    const text = `${first.who ? `${first.who}さんが` : 'だれかが'} ${first.name || '名前のない場所'} ${VERB[first.action] ?? 'を変えました'}`;
    return recent.length > 1 ? `${text}（ほか ${recent.length - 1} 件）` : text;
}

/**
 * サーバーのいまの一覧に置き換える。keep の鍵（いま選んでいるもの）がサーバーに無くなっていたら、手元のものを
 * 残す（開いているパネルを急に閉じて、書きかけを消さないように）。書きかけの値はパネルが自分で持っているので、
 * サーバーにあるものは選んでいてもサーバーの姿にする（開いている付箋に届いた返信が見えるように）。
 */
export function mergeLive<T>(remote: T[], local: T[], keyOf: (item: T) => string, keep: Set<string>): T[] {
    const gone = local.filter((x) => keep.has(keyOf(x)) && !hasKey(remote, keyOf, keyOf(x)));
    return gone.length === 0 ? remote : [...remote, ...gone];
}

/** 鍵のものが一覧にあるか */
export function hasKey<T>(items: T[], keyOf: (item: T) => string, key: string): boolean {
    return items.some((x) => keyOf(x) === key);
}

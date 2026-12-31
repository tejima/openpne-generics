import type { BlueprintItem } from './types.ts';

/** 選べない中身: 書き込む先の部屋が、見取り図で外されていて、SNS にもまだ無いもの */
export function orphaned(items: BlueprintItem[], chosen: ReadonlySet<number>, existing: string[]): Set<number> {
    const rooms = new Set(existing);
    items.forEach((item, i) => item.kind === 'group' && ((chosen.has(i) && !item.later) || item.result?.ok) && rooms.add(item.name));

    return new Set(items.flatMap((item, i) => ('group' in item && !rooms.has(item.group) ? [i] : [])));
}

/** これから建てるもの: 選んであり、部屋があり、まだ建っていない */
export function toBuild(items: BlueprintItem[], chosen: ReadonlySet<number>, existing: string[]): number[] {
    const lost = orphaned(items, chosen, existing);

    return items.flatMap((item, i) => (chosen.has(i) && !lost.has(i) && !item.result?.ok ? [i] : []));
}

/** 見ながら作っていく順。1 つずつ出し、そこで初めて、何をする所かを紹介する（SNS にもアプリにも詳しくない人が開くので） */
export const STEPS: { title: string; kinds: BlueprintItem['kind'][]; about: string; yes: string; no: string }[] = [
    { title: '名前と色', kinds: ['name', 'tagline', 'look'], about: 'SNS の表札です。開いた人がいちばん先に見る、名前とひとことと色を決めます。', yes: 'この名前と色にする', no: 'いまは決めない' },
    { title: '部屋', kinds: ['group'], about: '話題や係ごとに、話す場所を分けられます。この SNS では「グループ」と呼びます。人が増えてからでも足せるので、少なめで始めて大丈夫です。', yes: 'この部屋を作る', no: 'いまは作らない' },
    { title: 'はじめの書き込み', kinds: ['topic'], about: '部屋の中に、お知らせや話し合いを 1 件ずつ残せます。「トピック」と呼びます。全員が入る部屋に書いたものは、SNS ホームの「お知らせ」に並びます。', yes: 'これを書き込む', no: 'いまは書かない' },
    { title: '集まり', kinds: ['event'], about: '日にちの決まった集まりを知らせて、参加する人を集められます。「イベント」と呼びます。', yes: 'この集まりを知らせる', no: 'いまは知らせない' },
    {
        title: '長く残すページ',
        kinds: ['stock'],
        about: '参加者みんなに読んでもらう文書は、「Stock」という機能に置けます。ウィキペディアのような形で、参加者ならだれでも、あとから自由に書き換えられます。最初の下書きは、紹介文から用意しました。使っていいですか？',
        yes: 'はい、使う',
        no: 'いまは使わない',
    },
];

/** まだ決めていないもの */
const open = (item: BlueprintItem) => !item.result?.ok && !item.later;

/** いま見せる段の番号。全部決まっていれば -1 */
export const currentStep = (items: BlueprintItem[]) => STEPS.findIndex(({ kinds }) => items.some((item) => kinds.includes(item.kind) && open(item)));

/** 「1月24日（日）14:00」 */
export function eventDay(date: string, time?: string): string {
    const day = new Date(`${date}T00:00:00Z`);

    return `${day.getUTCMonth() + 1}月${day.getUTCDate()}日（${'日月火水木金土'.charAt(day.getUTCDay())}）${time ?? ''}`;
}

/** はじめに選んでおくもの。もとの文が見つからない催しは、日にちが AI の思い込みかもしれないので、オーナーが選ぶまで外しておく */
export function atFirst(items: BlueprintItem[]): Set<number> {
    return new Set(items.flatMap((item, i) => (item.kind === 'event' && item.from === null ? [] : [i])));
}

/** Stock の書き方の記号を外した、読むだけの文 */
export function plain(source: string): string {
    return source
        .replace(/^(=+)\s*(.*?)\s*\1$/gm, '$2')
        .replace(/^\*\s*/gm, '・')
        .replace(/'''|\[\[|\]\]/g, '')
        .replace(/\n{2,}/g, '\n');
}

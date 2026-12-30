import type { BlueprintItem } from './types.ts';

/** 選べない中身: 書き込む先の部屋が、見取り図で外されていて、SNS にもまだ無いもの */
export function orphaned(items: BlueprintItem[], chosen: ReadonlySet<number>, existing: string[]): Set<number> {
    const rooms = new Set(existing);
    items.forEach((item, i) => item.kind === 'group' && (chosen.has(i) || item.result?.ok) && rooms.add(item.name));

    return new Set(items.flatMap((item, i) => ('group' in item && !rooms.has(item.group) ? [i] : [])));
}

/** これから建てるもの: 選んであり、部屋があり、まだ建っていない */
export function toBuild(items: BlueprintItem[], chosen: ReadonlySet<number>, existing: string[]): number[] {
    const lost = orphaned(items, chosen, existing);

    return items.flatMap((item, i) => (chosen.has(i) && !lost.has(i) && !item.result?.ok ? [i] : []));
}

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

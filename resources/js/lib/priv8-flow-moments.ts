import type { SlotMark } from '@/lib/priv8-flow-slots';

/**
 * priv8: Flow の会話に 1 行で挟む、物の節目（kit-moments、App\Features\Priv8Kit\KitMoments）。
 * アンケートが締め切られた・チケットの販売が始まった、の 2 つだけ。書き込みではないので、未読にも通知にもならない。
 */
export interface KitMoment {
    key: string;
    kind: 'form' | 'ticket';
    at: string;
    href: string;
    title: string;
    text: string;
    detail: string | null;
    action: string;
}

/** タイムラインに時刻の順で挟むもの: 時間の枠の線と、物の節目 */
export type FlowMark = SlotMark | KitMoment;

const isMoment = (m: FlowMark): m is KitMoment => m.kind === 'form' || m.kind === 'ticket';

/** 枠の線と節目を時刻の順に混ぜる。どちらも時刻の順に並んで来る。同じ時刻なら枠の線が先 */
export function mixMarks(slots: SlotMark[], moments: KitMoment[]): FlowMark[] {
    if (moments.length === 0) return slots;
    return [...slots, ...moments].sort((a, b) => new Date(a.at).getTime() - new Date(b.at).getTime());
}

/** 間に何も挟まらずに続く節目を、ひとまとめ（配列）にする */
export function stackMoments(marks: FlowMark[]): (SlotMark | KitMoment[])[] {
    const out: (SlotMark | KitMoment[])[] = [];
    for (const mark of marks) {
        const last = out.at(-1);
        if (!isMoment(mark)) out.push(mark);
        else if (Array.isArray(last)) last.push(mark);
        else out.push([mark]);
    }
    return out;
}

/** 続けて並べる行の数。これより多ければ、新しいものだけを見せて残りをたたむ */
export const SHOWN_MOMENTS = 2;

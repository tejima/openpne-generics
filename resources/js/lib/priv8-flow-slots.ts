import type { GridImage } from '@/components/image-grid';
import type { KitCard } from '@/lib/priv8-kit';

/**
 * priv8: Flow の時間の枠（flow-time-slots-proto、2026-12-24、試作）。
 * 上の帯には次の1件（始まっていれば「いまは◯◯の時間」）を出し、過ぎた回の開始・終わりは線としてタイムラインに挟む。
 * 回はサーバー（FlowSlots::state）が開いて渡し、いまがどこかは画面の時計で決める。
 */
export interface Slot {
    id: number;
    title: string;
    startsAt: string;
    endsAt: string;
    recurrence: SlotRecurrence;
    /** 挿絵の出どころ（flow-slot-illustration）: bundled・upload・server、無ければ null */
    artSource?: 'bundled' | 'upload' | 'server' | null;
    artUrl?: string | null;
    /** 当番（flow-shifts、PRIV8_FLOW_SHIFTS がオンのときだけ）: 役目と人数 */
    rotaId?: number | null;
    minPeople?: number | null;
    maxPeople?: number | null;
}

/** 選べる同梱の絵 */
export interface SlotArtChoice {
    key: string;
    label: string;
    url: string;
}

/** くり返し: しない・毎日・毎週 */
export type SlotRecurrence = 'none' | 'daily' | 'weekly';

export interface SlotOccurrence {
    slotId: number;
    title: string;
    startsAt: string;
    endsAt: string;
    /** 予定どおりの開始（早始まり・早切り上げでも変わらない、その回の目印） */
    scheduledAt?: string;
    /** 予定の終わり。あれば、ここで終わらずに「終わりますか？」と聞く（flow-slot-ask-end）。endsAt は答えが無いときの終わり */
    plannedEnd?: string;
    /** 延長した（手で終えるまで続く） */
    extended?: boolean;
    /** その間に書き込みがあった（始まった回だけ） */
    spoken?: boolean;
    artUrl?: string | null;
    /** この回にまとめた物（flow-event-things）。見る人が見られる物だけ */
    things?: EventThing[];
    /** 終わった回の間に、会話へリンクが貼られた物 */
    talked?: KitCard[];
    /** 終わったあとの Stock を足せる */
    canWriteUp?: boolean;
}

/** イベントにまとめた物。id は、外すときの目印 */
export interface EventThing {
    id: number;
    card: KitCard;
    canRemove: boolean;
}

export interface SlotState {
    now: string;
    slots: Slot[];
    occurrences: SlotOccurrence[];
    canManage: boolean;
    canTry: boolean;
    /** イベントに物をまとめるか（PRIV8_FLOW_EVENT_THINGS） */
    events?: boolean;
    /** 枠の間の背景色と締めのカードを出すか（PRIV8_FLOW_SLOT_SCROLL） */
    scroll?: boolean;
    arts?: SlotArtChoice[];
    /** 挿絵のサーバーが設定されているか（PRIV8_SLOT_ART_SERVER） */
    artServer?: boolean;
    /** 当番が使えるか（PRIV8_FLOW_SHIFTS） */
    shifts?: boolean;
}

export type SlotBand = { kind: 'current'; occurrence: SlotOccurrence } | { kind: 'next'; occurrence: SlotOccurrence };

export interface SlotMark {
    /** 線の要素を探す鍵（降りてくる動きの行き先） */
    key: string;
    kind: 'start' | 'end';
    at: string;
    occurrence: SlotOccurrence;
}

const ms = (iso: string) => new Date(iso).getTime();

/** 上の帯: 始まっている回があればそれ（いちばん後に始まったもの）、無ければ次に始まる回 */
export function bandOf(occurrences: SlotOccurrence[], now: number): SlotBand | null {
    const current = occurrences.filter((o) => ms(o.startsAt) <= now && now < ms(o.endsAt)).at(-1);
    if (current) return { kind: 'current', occurrence: current };
    const next = occurrences.find((o) => ms(o.startsAt) > now);
    return next ? { kind: 'next', occurrence: next } : null;
}

export const markKey = (o: SlotOccurrence, kind: SlotMark['kind']) => `${o.slotId}-${o.startsAt}-${kind}`;

/** 過ぎた開始・終わりの線を時刻の順に（同じ時刻なら終わりを先に。前の枠が終わって次が始まる） */
export function marksOf(occurrences: SlotOccurrence[], now: number): SlotMark[] {
    const marks: SlotMark[] = [];
    for (const o of occurrences) {
        if (ms(o.startsAt) <= now) marks.push({ key: markKey(o, 'start'), kind: 'start', at: o.startsAt, occurrence: o });
        if (ms(o.endsAt) <= now) marks.push({ key: markKey(o, 'end'), kind: 'end', at: o.endsAt, occurrence: o });
    }
    return marks.sort((a, b) => ms(a.at) - ms(b.at) || (a.kind === b.kind ? 0 : a.kind === 'end' ? -1 : 1));
}

/** その時刻に続いている回があるか（開始の時刻は中、終わりの時刻は外。線の位置と同じ） */
export function insideSlot(occurrences: SlotOccurrence[], at: number): boolean {
    return occurrences.some((o) => ms(o.startsAt) <= at && at < ms(o.endsAt));
}

/** その線のすぐ手前（上）が、枠の中か。前の枠が終わると同時に次が始まるときは、終わりの線の手前だけが中 */
export function insideBefore(occurrences: SlotOccurrence[], mark: { at: string }): boolean {
    const at = ms(mark.at);
    return occurrences.some((o) => ms(o.startsAt) < at && at <= ms(o.endsAt));
}

/** 終わった回のまとめ（締めのカード、flow-slot-closing）。書き込みが無かった回には無い */
export interface SlotClosing {
    slotId: number;
    startsAt: string;
    endsAt: string;
    messageCount: number;
    first: { id: number; cursor: string };
    memberCount: number;
    members: { id: number; name: string; imageUrl: string | null; avatarColor: string | null; isAi: boolean }[];
    photoCount: number;
    photos: GridImage[];
}

/** 終わりの線に付くまとめ */
export const closingOf = (closings: SlotClosing[], mark: SlotMark): SlotClosing | null =>
    mark.kind === 'end' ? (closings.find((c) => c.slotId === mark.occurrence.slotId && ms(c.startsAt) === ms(mark.occurrence.startsAt)) ?? null) : null;

/** 続いている回の様子: ふつう・「終わりますか？」と聞いている・延長中 */
export function phaseOf(o: SlotOccurrence, now: number): 'running' | 'asking' | 'extended' {
    if (o.plannedEnd === undefined || now < ms(o.plannedEnd)) return 'running';
    return o.extended ? 'extended' : 'asking';
}

const DAY_MS = 86_400_000;

/** 枠の状態（FlowSlots::state）が渡す過去の日数。これより前の巻は、遡って読み込んだ分だけを別に聞く（flow-slot-archive） */
const RECENT_DAYS = 14;

/** 遡るたびに聞かないよう、一度に余分に聞く日数 */
const AHEAD_DAYS = 7;

/** 聞き終えた範囲（ミリ秒、from 以上 to 未満） */
export interface VolumeRange {
    from: number;
    to: number;
}

/**
 * 読み込んだ書き込み（first〜last）に掛かる古い巻のうち、まだ聞いていない範囲。無ければ null。
 * 1回は最長で1日、延長してもあと1日なので、最初の書き込みより2日前に始まった巻から聞く。聞き終えた範囲とは、いつもひと続きにする
 */
export function volumesToAsk(first: string | undefined, last: string | undefined, now: number, asked: VolumeRange | null): VolumeRange | null {
    if (first === undefined || last === undefined) return null;
    const from = ms(first) - 2 * DAY_MS;
    // 枠の状態が渡す分とは少し重ねる（同じ回は joinOccurrences で1つにする）。時計が進むたびに聞き直さないよう、日の単位で切る
    const to = Math.min(ms(last) + 1000, (Math.floor(now / DAY_MS) - RECENT_DAYS + 1) * DAY_MS);
    if (from >= to) return null;
    // 離れた所へ飛んだら、聞き直す
    if (asked === null || to < asked.from || from > asked.to) return { from: from - AHEAD_DAYS * DAY_MS, to };
    if (from < asked.from) return { from: from - AHEAD_DAYS * DAY_MS, to: asked.from };
    return to > asked.to ? { from: asked.to, to } : null;
}

/** 古い巻と、いまの前後の回をつなぐ。同じ回は、いまの前後の方を使う */
export function joinOccurrences(older: SlotOccurrence[], recent: SlotOccurrence[]): SlotOccurrence[] {
    if (older.length === 0) return recent;
    const key = (o: SlotOccurrence) => `${o.slotId}@${ms(o.startsAt)}`;
    const known = new Set(recent.map(key));
    return [...older.filter((o) => !known.has(key(o))), ...recent].sort((a, b) => ms(a.startsAt) - ms(b.startsAt) || a.slotId - b.slotId);
}

/** 最後の書き込みより後の線（タイムラインの一番下に並ぶ） */
export function trailingMarks<M extends { at: string }>(marks: M[], lastAt: string | null): M[] {
    if (lastAt === null) return marks;
    const last = ms(lastAt);
    return marks.filter((m) => ms(m.at) > last);
}

/** 「12/25（木）22:00 〜 23:00」。日をまたぐなら、終わりにも日付を付ける */
export function eventHours(o: SlotOccurrence): string {
    const end = o.plannedEnd ?? o.endsAt;
    const sameDay = new Date(o.startsAt).toDateString() === new Date(end).toDateString();
    return `${bannerDate(o.startsAt)} 〜 ${sameDay ? clockLabel(end) : bannerDate(end)}`;
}

/** 帯を開いたときに並べる回: いま続いている回と、このさきの回。いまの次の1件のほかは、くり返す回だと物の付いたものだけにする */
export function eventsAhead(occurrences: SlotOccurrence[], slots: Slot[], now: number, max = 6): SlotOccurrence[] {
    const repeats = new Set(slots.filter((s) => s.recurrence !== 'none').map((s) => s.id));
    let next = false;
    return occurrences
        .filter((o) => ms(o.endsAt) > now)
        .filter((o) => {
            if (ms(o.startsAt) <= now || (o.things?.length ?? 0) > 0 || !repeats.has(o.slotId)) return true;
            const first = !next;
            next = true;
            return first;
        })
        .slice(0, max);
}

/** 終わったあとの Stock の書き出し。スマホの Stock は見出しの中を畳むので、もとの会話へのリンクは先頭に置く。見られる人が Flow と違うので、題と日付のほかは写さない */
export function writeUpDraft(o: SlotOccurrence, firstUrl: string | null): { title: string; content: string } {
    const d = new Date(o.startsAt);
    return {
        title: `${o.title} ${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`,
        content: [...(firstUrl ? [`[${firstUrl} もとの会話]`, ''] : []), '== 決まったこと ==', '* ', '', '== 話したこと ==', '* ', '', '== 次にすること ==', '* '].join('\n'),
    };
}

/** 「あと3時間」「あと12分」「あと30秒」 */
export function untilLabel(diff: number): string {
    const s = Math.max(0, Math.ceil(diff / 1000));
    if (s < 60) return `あと${s}秒`;
    const m = Math.ceil(s / 60);
    if (m < 60) return `あと${m}分`;
    const h = Math.floor(m / 60);
    const rest = m % 60;
    if (h < 3 && rest > 0) return `あと${h}時間${rest}分`;
    if (h < 24) return `あと${h}時間`;
    return `あと${Math.floor(h / 24)}日`;
}

const pad = (n: number) => String(n).padStart(2, '0');
const WEEKDAYS = ['日', '月', '火', '水', '木', '金', '土'];

/** 同じ日なら「22:00」、1週間以内なら「木 22:00」、それより先は「1/8 22:00」 */
export function slotTimeLabel(iso: string, now: number): string {
    const d = new Date(iso);
    const n = new Date(now);
    const hm = `${pad(d.getHours())}:${pad(d.getMinutes())}`;
    if (d.toDateString() === n.toDateString()) return hm;
    if (Math.abs(d.getTime() - now) < 6 * 86_400_000) return `${WEEKDAYS[d.getDay()]} ${hm}`;
    return `${d.getMonth() + 1}/${d.getDate()} ${hm}`;
}

export const clockLabel = (iso: string) => {
    const d = new Date(iso);
    return `${pad(d.getHours())}:${pad(d.getMinutes())}`;
};

/** 挿絵のバナーの開催日「12/25（木）22:00」 */
export function bannerDate(iso: string): string {
    const d = new Date(iso);
    return `${d.getMonth() + 1}/${d.getDate()}（${WEEKDAYS[d.getDay()]}）${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

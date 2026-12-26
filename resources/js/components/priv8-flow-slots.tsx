import type { CSSProperties, ReactNode, RefObject } from 'react';
import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { ArrowUp, CalendarClock, ChevronDown, ImagePlus, Pencil, Plus, Square, Timer, Trash2, X } from 'lucide-react';
import { ImageGrid } from '@/components/image-grid';
import { xsrfHeader } from '@/lib/csrf';
import { bannerDate, clockLabel, phaseOf, type SlotBand, type SlotClosing, type SlotOccurrence, type SlotMark, type SlotRecurrence, type SlotState, slotTimeLabel, untilLabel, type VolumeRange, volumesToAsk } from '@/lib/priv8-flow-slots';

/**
 * priv8: Flow の時間の枠（flow-time-slots-proto、2026-12-24、試作）。
 * - 上の帯（スクロールしない1行）: 次の予定、始まっていれば「いまは◯◯の時間」
 * - 時刻が来ると、帯がタイムラインの本来の位置まで降りてきて開始の線になる（終わりも同じ）
 * - さかのぼって読んでいて行き先が見えないときは、降りる動きを省いて帯だけ変える
 */

const REFRESH_MS = 60_000;

/** 枠の状態を読み、画面の時計を回す。時計はサーバーとのずれを直したもの */
export function useFlowSlots(groupId: number, enabled: boolean) {
    const [state, setState] = useState<SlotState | null>(null);
    const offset = useRef(0);
    const [now, setNow] = useState(() => Date.now());

    const take = useCallback((next: SlotState) => {
        offset.current = new Date(next.now).getTime() - Date.now();
        setState(next);
        setNow(Date.now() + offset.current);
    }, []);

    const reload = useCallback(async () => {
        const res = await fetch(`/flow/${groupId}/slots`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (res.ok) take((await res.json()) as SlotState);
    }, [groupId, take]);

    const post = useCallback(
        async (path: string, body?: Record<string, unknown>) => {
            const res = await fetch(`/flow/${groupId}/slots${path}`, {
                method: 'POST',
                headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify(body ?? {}),
            });
            if (res.ok) take((await res.json()) as SlotState);
            return res.ok;
        },
        [groupId, take],
    );

    // 画像を上げる（挿絵、flow-slot-illustration）
    const upload = useCallback(
        async (path: string, form: FormData) => {
            const res = await fetch(`/flow/${groupId}/slots${path}`, { method: 'POST', headers: { ...xsrfHeader(), Accept: 'application/json' }, credentials: 'same-origin', body: form });
            if (res.ok) take((await res.json()) as SlotState);
            return res.ok;
        },
        [groupId, take],
    );

    useEffect(() => {
        setState(null);
        if (!enabled) return;
        void reload();
        const id = window.setInterval(() => void reload(), REFRESH_MS);
        return () => window.clearInterval(id);
    }, [reload, enabled]);

    // 時計は、次に枠が始まる・終わる瞬間にだけ進める（タイムライン全体を毎秒描き直さない）。帯の「あと◯秒」は帯が自分で数える
    useEffect(() => {
        const at = nextBoundary(state, now);
        if (at === null) return;
        const id = window.setTimeout(() => setNow(Date.now() + offset.current), Math.min(at - now + 30, 2 ** 31 - 1));
        return () => window.clearTimeout(id);
    }, [state, now]);

    // イベントに物を足す（flow-event-things）。足せなければ、わけを返す
    const addThing = useCallback(
        async (o: SlotOccurrence, href: string): Promise<string | null> => {
            try {
                const res = await fetch(`/flow/${groupId}/slots/${o.slotId}/things`, {
                    method: 'POST',
                    headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
                    credentials: 'same-origin',
                    body: JSON.stringify({ scheduled: o.scheduledAt ?? o.startsAt, href }),
                });
                const data = (await res.json()) as SlotState & { error?: string };
                if (res.ok) take(data);
                return res.ok ? null : (data.error ?? '足せませんでした');
            } catch {
                return '足せませんでした';
            }
        },
        [groupId, take],
    );

    return { state, now, post, upload, addThing, offset, reload };
}

/** いまより後で、いちばん近い開始・終わりの時刻 */
function nextBoundary(state: SlotState | null, now: number): number | null {
    let best: number | null = null;
    for (const o of state?.occurrences ?? []) {
        for (const t of [new Date(o.startsAt).getTime(), new Date(o.endsAt).getTime()]) {
            if (t > now && (best === null || t < best)) best = t;
        }
    }
    return best;
}

/** 帯の中だけで1秒ごとに進む時計 */
function useTicking(offset: RefObject<number>): number {
    const [now, setNow] = useState(() => Date.now() + offset.current);
    useEffect(() => {
        const id = window.setInterval(() => setNow(Date.now() + offset.current), 1000);
        return () => window.clearInterval(id);
    }, [offset]);
    return now;
}


/** 「もう始めちゃおっか」を出すのは、始まりの 8 日前から（FlowSlots::FUTURE_DAYS）。その先の予定は、うっかり始めないようにする */
const SOON = 8 * 86_400_000;

/** 上の帯。降りる動きのために、ひとつ前の見た目を覚えておく */
export function SlotBandBar({
    band,
    offset,
    canManage,
    onManage,
    onShift,
    extra,
    lastLook,
    open,
    onOpen,
}: {
    band: SlotBand | null;
    /** 帯に足す札（当番の「受付 2/4 人」、flow-shifts） */
    extra?: ReactNode;
    offset: RefObject<number>;
    canManage: boolean;
    onManage: () => void;
    /** その回をいま始める・いま終える（flow-slot-event-controls） */
    onShift?: (what: 'start' | 'end' | 'extend', occurrence: SlotOccurrence) => void;
    lastLook: RefObject<{ previous: string; current: string; rect: DOMRect | null }>;
    /** 帯を開いて、イベントにまとめた物を見る（flow-event-things）。設定がオフなら無い */
    open?: boolean;
    onOpen?: () => void;
}) {
    const ref = useRef<HTMLDivElement>(null);
    const now = useTicking(offset);
    useLayoutEffect(() => {
        const el = ref.current;
        if (!el) return;
        lastLook.current.previous = lastLook.current.current;
        lastLook.current.current = el.outerHTML;
        lastLook.current.rect = el.getBoundingClientRect();
    });

    if (band === null && !canManage) return null;
    const o = band?.occurrence;
    const current = band?.kind === 'current';
    // 予定の終わりに来たら「終わりますか？」（flow-slot-ask-end）
    const phase = o && current ? phaseOf(o, now) : null;
    const until = o?.plannedEnd ?? o?.endsAt ?? '';
    const asks = canManage && phase === 'asking';

    return (
        <div
            ref={ref}
            role="status"
            aria-label="次の時間の枠"
            className={`relative z-2 flex h-8 shrink-0 items-center gap-2 border-b px-4 text-sm shadow-sm transition-colors duration-700 ${
                current ? 'border-dc-blurple bg-dc-blurple text-dc-bright' : 'border-dc-edge bg-dc-side text-dc-soft'
            }`}
        >
            {current ? <Timer className="size-4 shrink-0" aria-hidden /> : <CalendarClock className="size-4 shrink-0 text-dc-muted" aria-hidden />}
            {o ? (
                current ? (
                    <span key={`c-${o.startsAt}`} className="min-w-0 flex-1 truncate motion-safe:animate-fade-in">
                        {/* 狭い幅では後ろが切れるので、聞くことを先に */}
                        {asks ? <span className="mr-2">終わりますか？</span> : 'いまは '}
                        <span className={asks ? 'opacity-80' : 'text-dc-bright'}>{o.title}の時間</span>
                        {phase === 'extended' && <span className="ml-2 opacity-80">延長中</span>}
                        {phase === 'running' && (
                            <span className="ml-2 opacity-80">〜{clockLabel(until)}（{untilLabel(new Date(until).getTime() - now).replace('あと', 'のこり')}）</span>
                        )}
                    </span>
                ) : (
                    <span key={`n-${o.startsAt}`} className="min-w-0 flex-1 truncate motion-safe:animate-fade-in">
                        <span className="mr-2 rounded bg-dc-active px-1 text-xs text-dc-muted">次</span>
                        <span className="text-dc-bright">{slotTimeLabel(o.startsAt, now)}</span>
                        <span className="ml-2 text-dc-bright">{o.title}の時間</span>
                        <span className="ml-2 text-dc-muted">{untilLabel(new Date(o.startsAt).getTime() - now)}</span>
                    </span>
                )
            ) : (
                <span className="min-w-0 flex-1 truncate text-dc-muted">次の時間の枠はありません</span>
            )}
            {o && onOpen && (
                <button
                    type="button"
                    onClick={onOpen}
                    aria-expanded={open === true}
                    aria-label={`${o.title}の時間とこれからの予定を${open ? '閉じる' : '開く'}`}
                    // 帯のどこを押しても開く（右のボタンは、その上に出す）
                    className="shrink-0 before:absolute before:inset-0 before:content-['']"
                >
                    <ChevronDown className={`size-4 transition-transform ${open ? 'rotate-180' : ''}`} aria-hidden />
                </button>
            )}
            {asks && o && onShift && (
                <>
                    <button type="button" onClick={() => onShift('end', o)} className="relative shrink-0 rounded bg-dc-bright px-2 py-0.5 text-xs text-dc-blurple hover:brightness-95">
                        終了する
                    </button>
                    <button type="button" onClick={() => onShift('extend', o)} className="relative shrink-0 rounded border border-dc-bright px-2 py-0.5 text-xs text-dc-bright hover:bg-dc-rail/20">
                        延長する
                    </button>
                </>
            )}
            {!asks && canManage && o && onShift && (current || new Date(o.startsAt).getTime() - now < SOON) && (
                <button
                    type="button"
                    onClick={() => onShift(current ? 'end' : 'start', o)}
                    title={current ? 'もう終わりにして次の話題へ' : 'もう始めちゃおっか'}
                    className={`relative shrink-0 rounded px-2 py-0.5 text-xs ${current ? 'bg-dc-bright text-dc-blurple hover:brightness-95' : 'bg-dc-green text-dc-bright hover:brightness-110'}`}
                >
                    {current ? (
                        <>
                            <span className="sm:hidden">終わりにする</span>
                            <span className="hidden sm:inline">もう終わりにして次の話題へ</span>
                        </>
                    ) : (
                        <>
                            <span className="sm:hidden">始めちゃう</span>
                            <span className="hidden sm:inline">もう始めちゃおっか</span>
                        </>
                    )}
                </button>
            )}
            {extra && <div className="relative flex shrink-0 items-center">{extra}</div>}
            {canManage && (
                <button type="button" onClick={onManage} aria-label="時間の枠を足す・消す" title="時間の枠" className={`relative shrink-0 ${current ? 'text-dc-bright' : 'text-dc-muted hover:text-dc-bright'}`}>
                    <Plus className="size-4" aria-hidden />
                </button>
            )}
        </div>
    );
}

/** 終わった回のまとめ（flow-slot-closing）。終わった回が増えたときだけ読み直す */
export function useSlotClosings(groupId: number, enabled: boolean, occurrences: SlotOccurrence[], now: number): SlotClosing[] {
    const [closings, setClosings] = useState<SlotClosing[]>([]);
    const ended = occurrences
        .filter((o) => new Date(o.endsAt).getTime() <= now)
        .map((o) => `${o.slotId}@${o.startsAt}~${o.endsAt}`)
        .join();
    useEffect(() => {
        setClosings([]);
        if (!enabled || ended === '') return;
        let alive = true;
        void fetch(`/flow/${groupId}/slots/closings`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then((res) => (res.ok ? (res.json() as Promise<{ closings: SlotClosing[] }>) : null))
            .then((data) => {
                if (alive && data) setClosings(data.closings);
            })
            // 読めなければ、まとめの無い終わりの線のまま
            .catch(() => undefined);
        return () => {
            alive = false;
        };
    }, [groupId, enabled, ended]);
    return closings;
}

interface OlderSlots {
    asked: VolumeRange | null;
    occurrences: SlotOccurrence[];
    closings: SlotClosing[];
}

/**
 * 15日以上前の巻（flow-slot-archive）。遡って読み込んだ書き込みに掛かる分だけを、足りない所から順に聞く。
 * 線や締めは書き込みの間に入って背が伸びるので、出す直前に beforeShow を呼ぶ（見ている位置を覚えておくため）
 */
export function useOlderSlots(groupId: number, enabled: boolean, first: string | undefined, last: string | undefined, now: number, beforeShow: () => void): OlderSlots {
    const [older, setOlder] = useState<OlderSlots>({ asked: null, occurrences: [], closings: [] });
    const need = enabled ? volumesToAsk(first, last, now, older.asked) : null;
    const from = need?.from;
    const to = need?.to;
    const show = useRef(beforeShow);
    show.current = beforeShow;
    // 聞くのは一度に1つ。遡り続けても途中でやめず、届いてから足りない分をまた聞く
    const asking = useRef(false);
    useEffect(() => {
        if (from === undefined || to === undefined || asking.current) return;
        asking.current = true;
        const query = new URLSearchParams({ from: new Date(from).toISOString(), to: new Date(to).toISOString() });
        void fetch(`/flow/${groupId}/slots/volumes?${query}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then((res) => (res.ok ? (res.json() as Promise<{ occurrences: SlotOccurrence[]; closings: SlotClosing[] }>) : null))
            .then((data) => {
                // 出すより先に戻す（出した直後に、続きを聞けるように）
                asking.current = false;
                if (!data) return;
                if (data.occurrences.length > 0) show.current();
                setOlder((now) => {
                    const joined = now.asked !== null && (now.asked.from === to || now.asked.to === from);
                    if (!joined || now.asked === null) return { asked: { from, to }, ...data };
                    return {
                        asked: { from: Math.min(now.asked.from, from), to: Math.max(now.asked.to, to) },
                        occurrences: [...now.occurrences, ...data.occurrences],
                        closings: [...now.closings, ...data.closings],
                    };
                });
            })
            // 読めなければ、線の無いまま。次に遡ったときにまた聞く
            .catch(() => {
                asking.current = false;
            });
    }, [groupId, from, to]);
    return older;
}

/**
 * 枠の間の背景（flow-slot-scroll）。
 * inside の間だけ、画面の幅いっぱいに紙の色を敷く。縁で囲まず、左右の余白も足さない（書き込みの位置を枠の外と揃える）。上下の余白は色の中に入れて、色を途切れさせない
 */
export function SlotPaper({ inside, edge, children }: { inside: boolean; edge?: 'start'; children?: ReactNode }) {
    return <div className={inside ? `flow-root bg-dc-scroll [--color-dc-row:var(--color-dc-scroll-row)] ${edge === 'start' ? 'mt-4' : ''}` : undefined}>{children}</div>;
}

/** 幅いっぱいの挿絵で始まる（）。絵の下の端は紙の色に溶かす */
function ScrollOpening({ mark, artUrl }: { mark: SlotMark; artUrl: string }) {
    return (
        <figure data-slot-mark={mark.key} role="separator" aria-label={`${mark.occurrence.title} ${bannerDate(mark.at)}`} className="relative">
            <img src={artUrl} alt="" loading="lazy" className="aspect-3/1 max-h-64 w-full object-cover" />
            <span className="absolute inset-x-0 bottom-0 h-1/3 bg-linear-to-b from-transparent to-dc-scroll" aria-hidden />
            <figcaption className="absolute right-4 bottom-3 left-4 flex w-fit max-w-full flex-wrap items-baseline gap-x-2 rounded-md bg-dc-rail/85 px-3 py-1.5 text-dc-bright shadow-lg">
                <span className="truncate text-base sm:text-lg">{mark.occurrence.title}</span>
                <span className="text-sm text-dc-soft">{bannerDate(mark.at)}</span>
            </figcaption>
        </figure>
    );
}

/**
 * 巻物の締め（flow-slot-closing）。
 * 細い金の線と題名、その時間の人・数・写真を真ん中に静かに置き、最後は紙の色を地の色へ溶かす。書き込みの無かった回は題名だけ
 */
function ScrollEnding({ mark, closing, onReplay, children }: { mark: SlotMark; closing?: SlotClosing | null; onReplay?: () => void; children?: ReactNode }) {
    const more = closing ? closing.photoCount - closing.photos.length : 0;
    return (
        <div data-slot-mark={mark.key}>
            <div role="separator" aria-label={`${clockLabel(mark.at)} ${mark.occurrence.title}の時間おわり`} className="flex items-center gap-4 px-4 pt-8">
                <span className="h-px flex-1 bg-linear-to-r from-transparent to-dc-scroll-edge" />
                <span className="min-w-0 truncate text-base text-dc-bright">{mark.occurrence.title}の時間</span>
                <span className="h-px flex-1 bg-linear-to-l from-transparent to-dc-scroll-edge" />
            </div>
            <p className="mt-1 text-center text-xs text-dc-soft">
                {clockLabel(mark.occurrence.startsAt)} 〜 {clockLabel(mark.at)} おわり
            </p>
            {closing && (
                <div className="mt-4 flex flex-col items-center gap-3 px-4 text-sm text-dc-soft">
                    <ul className="flex -space-x-2" aria-label="話した人">
                        {closing.members.map((m) => (
                            <li key={m.id} title={m.name} className="size-8 overflow-hidden rounded-full ring-2 ring-dc-scroll">
                                {m.imageUrl ? (
                                    <img src={m.imageUrl} alt={m.name} className="size-full object-cover" />
                                ) : (
                                    <span
                                        role="img"
                                        aria-label={m.name}
                                        className="flex size-full items-center justify-center bg-(--dc-avatar,var(--color-dc-blurple)) text-xs text-dc-bright"
                                        style={m.avatarColor ? ({ '--dc-avatar': m.avatarColor } as CSSProperties) : undefined}
                                    >
                                        {[...m.name][0] ?? '?'}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                    <p>
                        {closing.memberCount > 0 && `${closing.memberCount}人・`}書き込み {closing.messageCount}件{closing.photoCount > 0 && `・写真 ${closing.photoCount}枚`}
                    </p>
                    {closing.photos.length > 0 && <ImageGrid images={closing.photos} variant="boxed" />}
                    {more > 0 && <p className="-mt-2 text-xs">ほか {more}枚</p>}
                    {onReplay && (
                        <button type="button" onClick={onReplay} className="flex items-center gap-1 hover:text-dc-bright hover:underline">
                            <ArrowUp className="size-4" aria-hidden />
                            はじめから読む
                        </button>
                    )}
                </div>
            )}
            {children}
        </div>
    );
}

/** タイムラインに挟む開始・終わりの線。scroll なら巻物の始まり・締め（flow-slot-scroll）、でなければこれまでの線。children は、イベントにまとめた物 */
export function SlotLine({ mark, scroll, closing, onReplay, children }: { mark: SlotMark; scroll: boolean; closing?: SlotClosing | null; onReplay?: () => void; children?: ReactNode }) {
    if (!scroll) {
        return (
            <>
                <SlotRule mark={mark} className="mx-4 mt-6 mb-2" />
                {children}
            </>
        );
    }
    if (mark.kind === 'start') {
        const { artUrl } = mark.occurrence;
        return (
            <SlotPaper inside edge="start">
                {artUrl ? <ScrollOpening mark={mark} artUrl={artUrl} /> : <SlotRule mark={mark} className="my-3" />}
                {children}
            </SlotPaper>
        );
    }
    return (
        <>
            <SlotPaper inside>
                <ScrollEnding mark={mark} closing={closing} onReplay={onReplay}>
                    {children}
                </ScrollEnding>
            </SlotPaper>
            <div className="h-12 bg-linear-to-b from-dc-scroll to-dc-main" aria-hidden />
        </>
    );
}

function SlotRule({ mark, className }: { mark: SlotMark; className: string }) {
    const start = mark.kind === 'start';
    // 挿絵のある枠の始まりは、絵の上に題名と開催日のバナーを重ねた区切り（flow-slot-illustration。日付は絵に焼き込まない）
    if (start && mark.occurrence.artUrl) {
        return (
            <div data-slot-mark={mark.key} role="separator" aria-label={`${mark.occurrence.title} ${bannerDate(mark.at)}`} className={className}>
                <figure className="relative overflow-hidden rounded-lg border-t-4 border-dc-green bg-dc-side shadow">
                    <img src={mark.occurrence.artUrl} alt="" loading="lazy" className="aspect-3/1 max-h-48 w-full object-cover" />
                    <figcaption className="absolute right-2 bottom-2 left-2 flex w-fit max-w-full flex-wrap items-baseline gap-x-2 rounded-md bg-dc-rail/85 px-3 py-1.5 text-dc-bright shadow-lg sm:right-3 sm:bottom-3 sm:left-3">
                        <span className="truncate text-base sm:text-lg">{mark.occurrence.title}</span>
                        <span className="text-sm text-dc-soft">{bannerDate(mark.at)}</span>
                    </figcaption>
                </figure>
            </div>
        );
    }
    // 派手な線（flow-slot-bold-lines）: 太い色の帯と、真ん中に色のラベル。始まりは緑、終わりは赤
    return (
        <div
            data-slot-mark={mark.key}
            role="separator"
            aria-label={`${clockLabel(mark.at)} ${mark.occurrence.title}の時間${start ? 'はじまり' : 'おわり'}`}
            className={`flex items-center gap-2 ${className}`}
        >
            <span className={`h-1 flex-1 rounded-full ${start ? 'bg-dc-green' : 'bg-dc-red'}`} />
            <span className={`flex min-w-0 shrink items-center gap-1.5 rounded-full px-3 py-1 text-sm text-dc-bright shadow-lg ${start ? 'bg-dc-green' : 'bg-dc-red'}`}>
                {start ? <Timer className="size-4 shrink-0" aria-hidden /> : <Square className="size-3.5 shrink-0" aria-hidden />}
                <span className="shrink-0">{clockLabel(mark.at)}</span>
                <span className="truncate">{mark.occurrence.title}の時間</span>
                <span className="shrink-0">{start ? 'はじまり' : 'おわり'}</span>
            </span>
            <span className={`h-1 flex-1 rounded-full ${start ? 'bg-dc-green' : 'bg-dc-red'}`} />
        </div>
    );
}

/**
 * 新しく線ができたら、帯（ひとつ前の見た目）をそこまで降ろす。
 * 開いた直後に並ぶ線は動かさない。行き先が画面の外なら動かさない。
 */
export function useSlotDescend({
    marks,
    scroller,
    lastLook,
    ready,
    now,
}: {
    marks: SlotMark[];
    scroller: RefObject<HTMLDivElement | null>;
    lastLook: RefObject<{ previous: string; current: string; rect: DOMRect | null }>;
    ready: boolean;
    now: number;
}) {
    const known = useRef<Set<string> | null>(null);
    useLayoutEffect(() => {
        if (!ready) return;
        const keys = new Set(marks.map((m) => m.key));
        const before = known.current;
        known.current = keys;
        if (before === null) return;
        // いま来た線だけ。遡って読み込んだ昔の線は降ろさない
        const fresh = marks.filter((m) => !before.has(m.key) && new Date(m.at).getTime() > now - REFRESH_MS * 2).at(-1);
        const box = scroller.current;
        if (!fresh || !box) return;
        // 一番下を見ていたなら、線が見えるところまで送る（書き込みと同じ）
        const target = box.querySelector<HTMLElement>(`[data-slot-mark="${CSS.escape(fresh.key)}"]`);
        if (!target) return;
        if (box.scrollHeight - box.scrollTop - box.clientHeight < target.offsetHeight + 120) box.scrollTop = box.scrollHeight;
        const area = box.getBoundingClientRect();
        const to = target.getBoundingClientRect();
        const from = lastLook.current.rect;
        if (!from || to.bottom > area.bottom || to.top < area.top) return;
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        descend(lastLook.current.previous, from, target);
    }, [marks, scroller, lastLook, ready, now]);
}

function descend(html: string, from: DOMRect, target: HTMLElement) {
    const holder = document.createElement('div');
    holder.innerHTML = html;
    const ghost = holder.firstElementChild as HTMLElement | null;
    if (!ghost) return;
    ghost.removeAttribute('role');
    ghost.setAttribute('aria-hidden', 'true');
    Object.assign(ghost.style, {
        position: 'fixed',
        left: `${from.left}px`,
        top: `${from.top}px`,
        width: `${from.width}px`,
        height: `${from.height}px`,
        margin: '0',
        zIndex: '40',
        pointerEvents: 'none',
        borderRadius: '6px',
    });
    document.body.appendChild(ghost);
    const to = target.getBoundingClientRect();
    const dx = to.left - from.left;
    const dy = to.top + to.height / 2 - (from.top + from.height / 2);
    const scaleX = to.width / from.width;
    target.style.opacity = '0';
    const move = ghost.animate(
        [
            { transform: 'translate(0, 0) scale(1, 1)', opacity: 1, offset: 0 },
            { transform: `translate(0, 8px) scale(1, 1)`, opacity: 1, offset: 0.12 },
            { transform: `translate(${dx}px, ${dy}px) scale(${scaleX}, 1)`, opacity: 1, offset: 0.82 },
            { transform: `translate(${dx}px, ${dy}px) scale(${scaleX}, 0.2)`, opacity: 0, offset: 1 },
        ],
        { duration: 1600, easing: 'cubic-bezier(0.55, 0, 0.25, 1)' },
    );
    const done = () => {
        ghost.remove();
        target.style.opacity = '';
        target.animate([{ opacity: 0, transform: 'scaleX(0.6)' }, { opacity: 1, transform: 'scaleX(1)' }], { duration: 400, easing: 'ease-out' });
    };
    move.onfinish = done;
    move.oncancel = done;
}

/** 枠を足す・消す小さな画面（グループの管理者） */
export function SlotManager({
    state,
    now,
    post,
    upload,
    rotas,
    shiftWord = '当番',
    onClose,
}: {
    state: SlotState;
    now: number;
    post: (path: string, body?: Record<string, unknown>) => Promise<boolean>;
    upload: (path: string, form: FormData) => Promise<boolean>;
    /** 当番がオンのとき、枠に付けられる役目（flow-shifts） */
    rotas?: { id: number; title: string }[];
    /** 当番の呼び名（PRIV8_SHIFT_WORDS） */
    shiftWord?: string;
    onClose: () => void;
}) {
    const [title, setTitle] = useState('定例');
    const [art, setArt] = useState<string>(state.arts?.[0]?.key ?? '');
    const [artFor, setArtFor] = useState<number | null>(null);
    const [artError, setArtError] = useState<string | null>(null);
    // 直している枠（flow-slot-event-controls）。null なら足す
    const [editing, setEditing] = useState<number | null>(null);
    const [startsAt, setStartsAt] = useState(() => localInput(now + 3600_000));
    const [minutes, setMinutes] = useState(60);
    const [recurrence, setRecurrence] = useState<SlotRecurrence>('weekly');
    const [busy, setBusy] = useState(false);
    // 当番（flow-shifts）: 役目・最少・最大
    const [rotaId, setRotaId] = useState('');
    const [minPeople, setMinPeople] = useState(1);
    const [maxPeople, setMaxPeople] = useState('');
    const shiftBody = rotas ? { rota_id: rotaId ? Number(rotaId) : null, min_people: rotaId ? minPeople : null, max_people: rotaId && maxPeople ? Number(maxPeople) : null } : {};

    const add = async () => {
        if (!title.trim() || !startsAt) return;
        setBusy(true);
        const ok = editing !== null
            ? await post(`/${editing}`, { title: title.trim(), starts_at: new Date(startsAt).toISOString(), minutes, recurrence, ...shiftBody })
            : await post('', { title: title.trim(), starts_at: new Date(startsAt).toISOString(), minutes, recurrence, art: art || null, ...shiftBody });
        setBusy(false);
        if (ok) onClose();
    };

    return (
        <div className="absolute top-20 right-4 left-4 z-30 rounded-lg border border-dc-edge bg-dc-main p-4 text-sm text-dc-text shadow-xl md:left-auto md:w-96" role="dialog" aria-label="時間の枠">
            <div className="mb-3 flex items-center">
                <p className="flex-1 text-dc-bright">時間の枠</p>
                <button type="button" onClick={onClose} aria-label="閉じる" className="text-dc-muted hover:text-dc-bright">
                    <X className="size-4" aria-hidden />
                </button>
            </div>
            {state.slots.length > 0 && (
                <ul className="mb-4 space-y-1">
                    {state.slots.map((s) => (
                        <li key={s.id} className="rounded bg-dc-side px-2 py-1">
                          <div className="flex items-center gap-2">
                            <button type="button" onClick={() => { setArtFor(artFor === s.id ? null : s.id); setArtError(null); }} aria-label={`${s.title}の時間の絵を変える`} title="絵を変える" className="flex h-6 w-12 shrink-0 items-center justify-center overflow-hidden rounded bg-dc-input text-dc-muted hover:ring-1 hover:ring-dc-link">
                                {s.artUrl ? <img src={s.artUrl} alt="" className="h-full w-full object-cover" /> : <ImagePlus className="size-4" aria-hidden />}
                            </button>
                            <span className="min-w-0 flex-1 truncate">
                                {s.title}の時間 <span className="text-dc-muted">{recurrenceLabel(s.recurrence, s.startsAt)}{clockLabel(s.startsAt)}〜{clockLabel(s.endsAt)}</span>
                            </span>
                            <button
                                type="button"
                                onClick={() => {
                                    setEditing(s.id);
                                    setTitle(s.title);
                                    setStartsAt(localInput(new Date(s.startsAt).getTime(), false));
                                    setMinutes(Math.round((new Date(s.endsAt).getTime() - new Date(s.startsAt).getTime()) / 60_000));
                                    setRecurrence(s.recurrence);
                                    setRotaId(s.rotaId ? String(s.rotaId) : '');
                                    setMinPeople(s.minPeople ?? 1);
                                    setMaxPeople(s.maxPeople ? String(s.maxPeople) : '');
                                }}
                                aria-label={`${s.title}の時間を直す`}
                                title="直す"
                                className={editing === s.id ? 'text-dc-link' : 'text-dc-muted hover:text-dc-bright'}
                            >
                                <Pencil className="size-4" aria-hidden />
                            </button>
                            <button type="button" onClick={() => void post(`/${s.id}/delete`)} aria-label={`${s.title}の時間を消す`} className="text-dc-muted hover:text-dc-red">
                                <Trash2 className="size-4" aria-hidden />
                            </button>
                          </div>
                          {artFor === s.id && (
                            <ArtPicker
                                arts={state.arts ?? []}
                                server={state.artServer === true}
                                onBundled={(key) => void post(`/${s.id}/art`, { art: key }).then((ok) => ok && setArtFor(null))}
                                onUpload={(file) => {
                                    const form = new FormData();
                                    form.append('image', file);
                                    void upload(`/${s.id}/art`, form).then((ok) => (ok ? setArtFor(null) : setArtError('上げられませんでした（png・jpg・webp、4MB まで）')));
                                }}
                                onServer={(kind) => void post(`/${s.id}/art`, { server: true, kind }).then((ok) => (ok ? setArtFor(null) : setArtError('挿絵のサーバーから絵をもらえませんでした')))}
                                error={artError}
                            />
                          )}
                        </li>
                    ))}
                </ul>
            )}
            <div className="grid grid-cols-[auto_1fr] items-center gap-x-3 gap-y-2">
                <label htmlFor="slot-title" className="text-dc-muted">名前</label>
                <span className="flex items-center gap-1">
                    <input id="slot-title" value={title} onChange={(e) => setTitle(e.target.value)} maxLength={80} className="min-w-0 flex-1 rounded bg-dc-input px-2 py-1 text-dc-text" />
                    <span className="text-dc-muted">の時間</span>
                </span>
                <label htmlFor="slot-start" className="text-dc-muted">開始</label>
                <input id="slot-start" type="datetime-local" value={startsAt} onChange={(e) => setStartsAt(e.target.value)} className="rounded bg-dc-input px-2 py-1 text-dc-text" />
                <label htmlFor="slot-minutes" className="text-dc-muted">長さ</label>
                <span className="flex items-center gap-1">
                    <input id="slot-minutes" type="number" min={1} max={1440} value={minutes} onChange={(e) => setMinutes(Number(e.target.value))} className="w-20 rounded bg-dc-input px-2 py-1 text-dc-text" />
                    <span className="text-dc-muted">分</span>
                </span>
                <label htmlFor="slot-recurrence" className="text-dc-muted">くり返し</label>
                <select id="slot-recurrence" value={recurrence} onChange={(e) => setRecurrence(e.target.value as SlotRecurrence)} className="rounded bg-dc-input px-2 py-1 text-dc-text">
                    <option value="none">しない</option>
                    <option value="daily">毎日</option>
                    <option value="weekly">毎週</option>
                </select>
                {editing === null && <span className="text-dc-muted">絵</span>}
                {editing === null && <select aria-label="絵" value={art} onChange={(e) => setArt(e.target.value)} className="rounded bg-dc-input px-2 py-1 text-dc-text">
                    <option value="">なし（線だけ）</option>
                    {(state.arts ?? []).map((a) => (
                        <option key={a.key} value={a.key}>
                            {a.label}
                        </option>
                    ))}
                </select>}
                {rotas && (
                    <>
                        <label htmlFor="slot-rota" className="text-dc-muted">{shiftWord}</label>
                        <select id="slot-rota" value={rotaId} onChange={(e) => setRotaId(e.target.value)} className="rounded bg-dc-input px-2 py-1 text-dc-text">
                            <option value="">なし</option>
                            {rotas.map((r) => (
                                <option key={r.id} value={r.id}>
                                    {r.title}
                                </option>
                            ))}
                        </select>
                        {rotaId && (
                            <>
                                <span className="text-dc-muted">人数</span>
                                <span className="flex items-center gap-1">
                                    <input aria-label="最少人数" type="number" min={0} max={500} value={minPeople} onChange={(e) => setMinPeople(Number(e.target.value))} className="w-16 rounded bg-dc-input px-2 py-1 text-dc-text" />
                                    <span className="text-dc-muted">〜</span>
                                    <input aria-label="最大人数" type="number" min={1} max={500} value={maxPeople} placeholder="上限なし" onChange={(e) => setMaxPeople(e.target.value)} className="w-24 rounded bg-dc-input px-2 py-1 text-dc-text" />
                                    <span className="text-dc-muted">人</span>
                                </span>
                            </>
                        )}
                    </>
                )}
            </div>
            <div className="mt-4 flex items-center gap-2">
                {state.canTry && (
                    <button type="button" onClick={() => void post('/try').then((ok) => ok && onClose())} className="rounded px-3 py-1 text-dc-link hover:underline">
                        試す（30秒後に1分）
                    </button>
                )}
                {editing !== null && (
                    <button type="button" onClick={() => setEditing(null)} className="ml-auto rounded px-3 py-1 text-dc-muted hover:underline">
                        やめる
                    </button>
                )}
                <button type="button" disabled={busy} onClick={() => void add()} className={`${editing === null ? 'ml-auto' : ''} rounded bg-dc-blurple px-4 py-1 text-dc-bright hover:brightness-110 disabled:opacity-50`}>
                    {editing === null ? '足す' : '直す'}
                </button>
            </div>
        </div>
    );
}

function recurrenceLabel(recurrence: SlotRecurrence, startsAt: string): string {
    const d = new Date(startsAt);
    if (recurrence === 'daily') return '毎日 ';
    if (recurrence === 'weekly') return `毎週${'日月火水木金土'[d.getDay()]}曜 `;
    return `${d.getMonth() + 1}/${d.getDate()} `;
}

function localInput(t: number, round = true): string {
    const d = new Date(t);
    if (round) d.setMinutes(0, 0, 0);
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

/** 枠の絵を選ぶ: 同梱の絵・画像を上げる・挿絵のサーバーに頼む（設定があるときだけ）・外す */
function ArtPicker({
    arts,
    server,
    onBundled,
    onUpload,
    onServer,
    error,
}: {
    arts: { key: string; label: string; url: string }[];
    server: boolean;
    onBundled: (key: string) => void;
    onUpload: (file: File) => void;
    onServer: (kind: string) => void;
    error: string | null;
}) {
    const file = useRef<HTMLInputElement>(null);
    return (
        <div className="mt-2 space-y-2">
            <div className="grid grid-cols-3 gap-1.5">
                {arts.map((a) => (
                    <button key={a.key} type="button" onClick={() => onBundled(a.key)} className="overflow-hidden rounded text-left hover:ring-2 hover:ring-dc-link" title={a.label}>
                        <img src={a.url} alt="" className="aspect-3/1 w-full object-cover" />
                        <span className="block truncate bg-dc-input px-1 text-xs text-dc-soft">{a.label}</span>
                    </button>
                ))}
            </div>
            <div className="flex flex-wrap items-center gap-3 text-xs">
                <button type="button" onClick={() => file.current?.click()} className="text-dc-link hover:underline">
                    画像を上げる
                </button>
                <input
                    ref={file}
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    hidden
                    onChange={(e) => {
                        const f = e.target.files?.[0];
                        e.target.value = '';
                        if (f) onUpload(f);
                    }}
                />
                {server && (
                    <button type="button" onClick={() => onServer(arts[0]?.key ?? 'other')} className="text-dc-link hover:underline" title="題名と種類だけを送ります">
                        挿絵のサーバーに頼む
                    </button>
                )}
                <button type="button" onClick={() => onBundled('none')} className="text-dc-muted hover:underline">
                    絵を外す
                </button>
            </div>
            {error && <p className="text-xs text-dc-red">{error}</p>}
        </div>
    );
}

import { useCallback, useEffect, useState } from 'react';
import { CalendarPlus, Hand, Megaphone, Pencil, Trash2, X } from 'lucide-react';
import { xsrfHeader } from '@/lib/csrf';
import { bannerDate, clockLabel } from '@/lib/priv8-flow-slots';
import { canRaise, canWithdraw, countLabel, PHASE_LABELS, STATUS_LABELS, type ShiftItem, type ShiftRota, type ShiftState } from '@/lib/priv8-flow-shifts';

/**
 * priv8: 当番（flow-shifts）。帯の札と、足りない順の一覧・役目。
 * Humans・Realities（AGPL）の考え方だけを借りて独自に書いたもの。
 */
const REFRESH_MS = 60_000;

const ERRORS: Record<string, string> = {
    full: '満員です',
    taken: 'この回にはもう申し込んでいます（辞退・断られた回には手を挙げ直せません）',
    ended: 'この回は終わっています',
    'not-member': 'グループのメンバーだけが入れます',
    'not-allowed': 'その操作はできません',
};

export function useFlowShifts(groupId: number, enabled: boolean) {
    const [state, setState] = useState<ShiftState | null>(null);
    const [error, setError] = useState<string | null>(null);

    const reload = useCallback(async () => {
        const res = await fetch(`/flow/${groupId}/shifts`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (res.ok) setState((await res.json()) as ShiftState);
    }, [groupId]);

    const post = useCallback(
        async (path: string, body?: Record<string, unknown>) => {
            const res = await fetch(`/flow/${groupId}/shifts${path}`, {
                method: 'POST',
                headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify(body ?? {}),
            });
            if (res.ok) {
                setState((await res.json()) as ShiftState);
                setError(null);
            } else {
                const data = (await res.json().catch(() => ({}))) as { error?: string };
                setError(ERRORS[data.error ?? ''] ?? 'うまくいきませんでした');
            }
            return res.ok;
        },
        [groupId],
    );

    const draft = useCallback(
        async (item: ShiftItem) => {
            const res = await fetch(`/flow/${groupId}/shifts/${item.slotId}/draft?scheduled=${encodeURIComponent(item.scheduledAt)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            return res.ok ? ((await res.json()) as { text: string }).text : null;
        },
        [groupId],
    );

    useEffect(() => {
        setState(null);
        if (!enabled) return;
        void reload();
        const id = window.setInterval(() => void reload(), REFRESH_MS);
        return () => window.clearInterval(id);
    }, [reload, enabled]);

    return { state, error, post, draft, reload };
}

/** 帯の札: 「受付 2/4 人・あと 2 人」。押すと当番の一覧が開く */
export function ShiftChip({ item, current, onOpen }: { item: ShiftItem; current: boolean; onOpen: () => void }) {
    const mine = item.mine === 'confirmed' || item.mine === 'pending';
    return (
        <button
            type="button"
            onClick={onOpen}
            title="当番の一覧"
            className={`shrink-0 rounded px-2 py-0.5 text-xs ${
                item.short > 0 ? 'bg-dc-red text-dc-bright' : current ? 'bg-dc-rail/30 text-dc-bright' : 'bg-dc-active text-dc-text'
            } hover:brightness-110`}
        >
            {mine ? (item.mine === 'pending' ? '申し込み中・' : '入っています・') : ''}
            {countLabel(item)}
        </button>
    );
}

const scheduleLabel = (item: ShiftItem) => `${bannerDate(item.startsAt)}〜${clockLabel(item.endsAt)}`;

export function ShiftPanel({
    groupId,
    state,
    error,
    post,
    draft,
    onDraft,
    onClose,
}: {
    groupId: number;
    state: ShiftState;
    error: string | null;
    post: (path: string, body?: Record<string, unknown>) => Promise<boolean>;
    draft: (item: ShiftItem) => Promise<string | null>;
    /** 声かけの案を書く欄に入れる（出すかは世話役が決める） */
    onDraft: (text: string) => void;
    onClose: () => void;
}) {
    const w = state.words;
    return (
        <div className="absolute top-20 right-4 left-4 z-30 max-h-[70vh] overflow-y-auto rounded-lg border border-dc-edge bg-dc-main p-4 text-sm text-dc-text shadow-xl md:left-auto md:w-[28rem]" role="dialog" aria-label={w.shift}>
            <div className="mb-3 flex items-center gap-2">
                <p className="flex-1 text-dc-bright">{w.shift}（足りない順）</p>
                <a href={`/flow/${groupId}/shifts/calendar.ics`} className="flex items-center gap-1 text-xs text-dc-link hover:underline" title="自分の確定した当番をカレンダーに入れる">
                    <CalendarPlus className="size-4" aria-hidden />
                    カレンダー
                </a>
                <button type="button" onClick={onClose} aria-label="閉じる" className="text-dc-muted hover:text-dc-bright">
                    <X className="size-4" aria-hidden />
                </button>
            </div>
            {error && <p className="mb-2 rounded bg-dc-red/15 px-2 py-1 text-dc-red" role="alert">{error}</p>}
            {state.board.length === 0 ? (
                <p className="mb-4 text-dc-muted">これから 8 日の{w.shift}はありません。時間の枠に{w.rota}を付けると、ここに並びます。</p>
            ) : (
                <ul className="mb-4 space-y-2">
                    {state.board.map((item) => (
                        <ShiftRow key={`${item.slotId}-${item.scheduledAt}`} item={item} state={state} post={post} draft={draft} onDraft={onDraft} />
                    ))}
                </ul>
            )}
            <RotaList state={state} post={post} />
        </div>
    );
}

function ShiftRow({
    item,
    state,
    post,
    draft,
    onDraft,
}: {
    item: ShiftItem;
    state: ShiftState;
    post: (path: string, body?: Record<string, unknown>) => Promise<boolean>;
    draft: (item: ShiftItem) => Promise<string | null>;
    onDraft: (text: string) => void;
}) {
    const [assignee, setAssignee] = useState('');
    const [call, setCall] = useState<string | null>(null);
    const at = { scheduled: item.scheduledAt };
    const live = item.signups.filter((s) => s.status === 'pending' || s.status === 'confirmed' || s.status === 'no_show');
    const candidates = state.members.filter((m) => !item.signups.some((s) => s.memberId === m.id));

    return (
        <li className={`rounded border-l-4 bg-dc-side px-3 py-2 ${item.ended ? 'border-dc-edge opacity-70' : item.short > 0 ? 'border-dc-red' : 'border-dc-green'}`}>
            <div className="flex flex-wrap items-center gap-x-2">
                <span className="text-dc-bright">{item.title}</span>
                {item.rota && <span className="text-xs text-dc-muted">{item.rota.title}</span>}
                <span className="ml-auto text-xs text-dc-muted">{scheduleLabel(item)}</span>
            </div>
            <div className="mt-1 flex flex-wrap items-center gap-2">
                <span className={item.short > 0 ? 'text-dc-red' : 'text-dc-soft'}>{countLabel(item)}</span>
                {item.pending > 0 && <span className="text-xs text-dc-muted">申し込み中 {item.pending}</span>}
                {item.mine && <span className="rounded bg-dc-active px-1 text-xs">{STATUS_LABELS[item.mine]}</span>}
                <span className="ml-auto flex gap-2">
                    {canRaise(item) && (
                        <button type="button" onClick={() => void post(`/${item.slotId}/signup`, at)} className="flex items-center gap-1 rounded bg-dc-green px-2 py-0.5 text-xs text-dc-bright hover:brightness-110">
                            <Hand className="size-3.5" aria-hidden />
                            手を挙げる
                        </button>
                    )}
                    {canWithdraw(item) && (
                        <button type="button" onClick={() => void post(`/${item.slotId}/withdraw`, at)} className="rounded px-2 py-0.5 text-xs text-dc-muted hover:text-dc-red hover:underline">
                            取り消す
                        </button>
                    )}
                </span>
            </div>
            {live.length > 0 && (
                <ul className="mt-1 flex flex-wrap gap-1">
                    {live.map((s) => (
                        <li key={s.id} className="flex items-center gap-1 rounded bg-dc-input px-1.5 py-0.5 text-xs">
                            <span className={s.status === 'no_show' ? 'line-through' : ''}>{s.name}</span>
                            {s.status !== 'confirmed' && <span className="text-dc-muted">{STATUS_LABELS[s.status]}</span>}
                            {item.canSteward && s.status === 'pending' && (
                                <>
                                    <button type="button" onClick={() => void post(`/signups/${s.id}`, { move: 'confirm' })} className="text-dc-green hover:underline">確定</button>
                                    <button type="button" onClick={() => void post(`/signups/${s.id}`, { move: 'refuse' })} className="text-dc-red hover:underline">断る</button>
                                </>
                            )}
                            {item.canSteward && s.status === 'confirmed' && item.started && (
                                <button type="button" onClick={() => void post(`/signups/${s.id}`, { move: 'no_show' })} className="text-dc-muted hover:text-dc-red hover:underline">来なかった</button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {item.canSteward && !item.ended && (
                <div className="mt-2 flex flex-wrap items-center gap-2">
                    {candidates.length > 0 && (
                        <>
                            <select aria-label="入れる人" value={assignee} onChange={(e) => setAssignee(e.target.value)} className="min-w-0 rounded bg-dc-input px-1 py-0.5 text-xs">
                                <option value="">人を選ぶ</option>
                                {candidates.map((m) => (
                                    <option key={m.id} value={m.id}>{m.name}</option>
                                ))}
                            </select>
                            <button type="button" disabled={!assignee} onClick={() => void post(`/${item.slotId}/assign`, { ...at, member_id: Number(assignee) }).then((ok) => ok && setAssignee(''))} className="rounded px-2 py-0.5 text-xs text-dc-link hover:underline disabled:opacity-50">
                                入れる
                            </button>
                        </>
                    )}
                    {item.short > 0 && (
                        <button type="button" onClick={() => void draft(item).then(setCall)} className="ml-auto flex items-center gap-1 rounded px-2 py-0.5 text-xs text-dc-link hover:underline">
                            <Megaphone className="size-3.5" aria-hidden />
                            声かけの案
                        </button>
                    )}
                </div>
            )}
            {call !== null && (
                <div className="mt-2 rounded bg-dc-input p-2 text-xs">
                    <p className="whitespace-pre-wrap">{call}</p>
                    <div className="mt-1 flex justify-end gap-2">
                        <button type="button" onClick={() => setCall(null)} className="text-dc-muted hover:underline">やめる</button>
                        <button type="button" onClick={() => { onDraft(call); setCall(null); }} className="rounded bg-dc-blurple px-2 py-0.5 text-dc-bright hover:brightness-110">
                            書く欄に入れる
                        </button>
                    </div>
                </div>
            )}
        </li>
    );
}

function RotaList({ state, post }: { state: ShiftState; post: (path: string, body?: Record<string, unknown>) => Promise<boolean> }) {
    const w = state.words;
    const [editing, setEditing] = useState<number | null>(null);
    const [title, setTitle] = useState('');
    const [phase, setPhase] = useState<string>('');
    const [approval, setApproval] = useState(false);
    const [steward, setSteward] = useState('');
    const [weight, setWeight] = useState(1);
    const [open, setOpen] = useState(false);

    const fill = (r: ShiftRota | null) => {
        setEditing(r?.id ?? null);
        setTitle(r?.title ?? '');
        setPhase(r?.phase ?? '');
        setApproval(r?.needsApproval ?? false);
        setSteward(r?.stewardId ? String(r.stewardId) : '');
        setWeight(r?.weight ?? 1);
        setOpen(true);
    };
    const save = async () => {
        if (!title.trim()) return;
        const body = { title: title.trim(), phase: phase || null, needs_approval: approval, steward_member_id: steward ? Number(steward) : null, weight };
        if (await post(editing === null ? '/rotas' : `/rotas/${editing}`, body)) setOpen(false);
    };

    return (
        <div className="border-t border-dc-edge pt-3">
            <p className="mb-2 text-dc-bright">{w.rota}</p>
            {state.rotas.length === 0 && <p className="mb-2 text-dc-muted">{w.rota}はまだありません。</p>}
            <ul className="mb-2 space-y-1">
                {state.rotas.map((r) => (
                    <li key={r.id} className="flex items-center gap-2 rounded bg-dc-side px-2 py-1">
                        {/* 世話役の空いた役目に赤い印（Realities の空きの印の考え方） */}
                        <span aria-hidden className={`size-2.5 shrink-0 rounded-full ${r.stewardId === null ? 'bg-dc-red' : 'bg-dc-green'}`} />
                        <span className="min-w-0 flex-1 truncate">
                            {r.title}
                            {r.phase && <span className="ml-1 text-xs text-dc-muted">{PHASE_LABELS[r.phase]}</span>}
                            {r.needsApproval && <span className="ml-1 text-xs text-dc-muted">承認あり</span>}
                            {r.weight > 1 && <span className="ml-1 text-xs text-dc-muted">重み×{r.weight}</span>}
                        </span>
                        <span className={`shrink-0 text-xs ${r.stewardId === null ? 'text-dc-red' : 'text-dc-muted'}`}>
                            {w.steward}: {r.stewardName ?? 'いません'}
                        </span>
                        {state.canManage && (
                            <>
                                <button type="button" onClick={() => fill(r)} aria-label={`${r.title}を直す`} className="text-dc-muted hover:text-dc-bright">
                                    <Pencil className="size-4" aria-hidden />
                                </button>
                                <button type="button" onClick={() => void post(`/rotas/${r.id}/delete`)} aria-label={`${r.title}を消す`} className="text-dc-muted hover:text-dc-red">
                                    <Trash2 className="size-4" aria-hidden />
                                </button>
                            </>
                        )}
                    </li>
                ))}
            </ul>
            {state.canManage && !open && (
                <button type="button" onClick={() => fill(null)} className="text-dc-link hover:underline">
                    {w.rota}を足す
                </button>
            )}
            {state.canManage && open && (
                <div className="grid grid-cols-[auto_1fr] items-center gap-x-3 gap-y-2 rounded bg-dc-side p-2">
                    <label htmlFor="rota-title" className="text-dc-muted">名前</label>
                    <input id="rota-title" value={title} onChange={(e) => setTitle(e.target.value)} maxLength={80} className="min-w-0 rounded bg-dc-input px-2 py-1" />
                    <label htmlFor="rota-phase" className="text-dc-muted">期間</label>
                    <select id="rota-phase" value={phase} onChange={(e) => setPhase(e.target.value)} className="rounded bg-dc-input px-2 py-1">
                        <option value="">なし</option>
                        <option value="build">設営</option>
                        <option value="event">本番</option>
                        <option value="strike">撤収</option>
                    </select>
                    <label htmlFor="rota-steward" className="text-dc-muted">{w.steward}</label>
                    <select id="rota-steward" value={steward} onChange={(e) => setSteward(e.target.value)} className="rounded bg-dc-input px-2 py-1">
                        <option value="">いない</option>
                        {state.members.map((m) => (
                            <option key={m.id} value={m.id}>{m.name}</option>
                        ))}
                    </select>
                    <label htmlFor="rota-weight" className="text-dc-muted">重み</label>
                    <select id="rota-weight" value={weight} onChange={(e) => setWeight(Number(e.target.value))} className="rounded bg-dc-input px-2 py-1">
                        <option value={1}>ふつう（×1）</option>
                        <option value={3}>大事（×3）</option>
                        <option value={6}>欠かせない（×6）</option>
                    </select>
                    <span className="text-dc-muted">承認</span>
                    <label className="flex items-center gap-2">
                        <input type="checkbox" checked={approval} onChange={(e) => setApproval(e.target.checked)} />
                        {w.steward}が確定する
                    </label>
                    <div className="col-span-2 flex justify-end gap-2">
                        <button type="button" onClick={() => setOpen(false)} className="px-2 text-dc-muted hover:underline">やめる</button>
                        <button type="button" onClick={() => void save()} className="rounded bg-dc-blurple px-3 py-1 text-dc-bright hover:brightness-110">
                            {editing === null ? '足す' : '直す'}
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}

import { useCallback, useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { Megaphone, X } from 'lucide-react';
import { xsrfHeader } from '@/lib/csrf';

/**
 * priv8: Flow のお知らせ（@everyone、flow-announcements-proto、2026-12-24、試作）。
 * - サイトの管理者が「@everyone」を付けて書くと、出す前に確かめ、ふつうに書き込んでからお知らせにする
 * - 未読のお知らせは、どのチャンネルを開いていても上の帯に出す（時間の枠より先）。読むと消える
 * - お知らせの書き込み（元と、全員のグループへの写し）は見た目を変える
 */

export const ANNOUNCE_TOKEN = '@everyone';

const REFRESH_MS = 60_000;

export type AnnouncementQuota = { daily: number; monthly: number; todayLeft: number; monthLeft: number };

export type UnreadAnnouncement = { id: number; title: string; at: string; author: string | null; origin: string | null; url: string };

export type AnnouncedMessage = {
    announcementId: number;
    origin: string | null;
    originGroupId: number;
    copy: boolean;
    reads: number | null;
    recipients: number | null;
};

export type AnnouncementState = {
    canAnnounce: boolean;
    quota: AnnouncementQuota | null;
    everyoneGroup: string | null;
    unread: UnreadAnnouncement[];
    messages: Record<string, AnnouncedMessage>;
    mail: boolean;
};

export type AnnounceResult = { ok: true } | { ok: false; reason: string };

export function useFlowAnnouncements(enabled: boolean) {
    const [state, setState] = useState<AnnouncementState | null>(null);

    const reload = useCallback(async () => {
        const res = await fetch('/flow/announcements', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (res.ok) setState((await res.json()) as AnnouncementState);
    }, []);

    const post = useCallback(async (path: string, body: Record<string, unknown> = {}) => {
        return fetch(path, {
            method: 'POST',
            headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(body),
        });
    }, []);

    const read = useCallback(
        async (id: number) => {
            // 押したらすぐ帯から外す（読み込みを待たない）
            setState((now) => (now ? { ...now, unread: now.unread.filter((u) => u.id !== id) } : now));
            const res = await post(`/flow/announcements/${id}/read`);
            if (res.ok) setState((await res.json()) as AnnouncementState);
        },
        [post],
    );

    const announce = useCallback(
        async (groupId: number, messageId: number): Promise<AnnounceResult> => {
            const res = await post(`/flow/${groupId}/announcements`, { message_id: messageId });
            const data = (await res.json().catch(() => null)) as (AnnouncementState & { error?: string }) | null;
            if (res.ok && data) {
                setState(data);
                return { ok: true };
            }
            void reload();
            return { ok: false, reason: data?.error ?? String(res.status) };
        },
        [post, reload],
    );

    useEffect(() => {
        setState(null);
        if (!enabled) return;
        void reload();
        const id = window.setInterval(() => {
            if (!document.hidden) void reload();
        }, REFRESH_MS);
        return () => window.clearInterval(id);
    }, [reload, enabled]);

    return { state, read, announce, reload };
}

/** 本文に @everyone があるか（前後が語の一部でないもの） */
export function mentionsEveryone(body: string): boolean {
    return /(^|[^\w@])@everyone(?![\w])/u.test(body);
}

/** 上の帯: 未読のお知らせ。押すと開いて読んだことにする。×は開かずに読んだことにする */
export function AnnouncementBand({ items, onRead }: { items: UnreadAnnouncement[]; onRead: (id: number) => void }) {
    const first = items[0];
    if (!first) return null;
    const rest = items.length - 1;
    return (
        <div className="flex h-8 shrink-0 items-center gap-2 bg-dc-red px-4 text-sm text-dc-bright motion-safe:animate-fade-in" role="status">
            <button
                type="button"
                onClick={() => {
                    onRead(first.id);
                    router.visit(first.url);
                }}
                className="flex min-w-0 flex-1 items-center gap-2 text-left hover:underline"
            >
                <Megaphone className="size-4 shrink-0" aria-hidden />
                <span className="shrink-0">お知らせ:</span>
                <span className="truncate">{first.title}</span>
                {first.origin && <span className="hidden shrink-0 opacity-80 sm:inline">#{first.origin}</span>}
                {rest > 0 && <span className="shrink-0 rounded-full bg-dc-bright px-1.5 text-xs text-dc-red">ほか{rest}件</span>}
            </button>
            <button type="button" onClick={() => onRead(first.id)} aria-label="読んだことにする" title="読んだことにする" className="shrink-0 opacity-80 hover:opacity-100">
                <X className="size-4" aria-hidden />
            </button>
        </div>
    );
}

/** お知らせの書き込みの上に付ける印（写しなら元のチャンネル、管理者には読んだ人の数） */
export function AnnouncementTag({ info }: { info: AnnouncedMessage }) {
    return (
        <p className="mb-0.5 flex flex-wrap items-center gap-2 text-xs text-dc-red">
            <span className="flex items-center gap-1">
                <Megaphone className="size-3.5" aria-hidden />
                お知らせ（@everyone）
            </span>
            {info.copy && info.origin && <span className="text-dc-muted">元: #{info.origin}</span>}
            {info.reads !== null && info.recipients !== null && (
                <span className="text-dc-muted">
                    読んだ人 {info.reads}/{info.recipients}
                </span>
            )}
        </p>
    );
}

/** 出す前に確かめる。上限に達していればお知らせにはできない（ふつうの書き込みとしては出せる） */
export function AnnounceConfirm({
    state,
    onAnnounce,
    onPlain,
    onClose,
}: {
    state: AnnouncementState;
    onAnnounce: () => void;
    onPlain: () => void;
    onClose: () => void;
}) {
    const ok = useRef<HTMLButtonElement>(null);
    const quota = state.quota;
    const left = quota ? Math.min(quota.todayLeft, quota.monthLeft) : 0;
    useEffect(() => {
        ok.current?.focus();
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                onClose();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);
    return (
        <>
            <button type="button" aria-label="やめる" onClick={onClose} className="fixed inset-0 z-40 bg-dc-rail/70" />
            <div role="dialog" aria-modal="true" aria-label="お知らせとして出す" className="fixed top-1/2 left-1/2 z-50 w-11/12 max-w-md -translate-x-1/2 -translate-y-1/2 rounded-lg bg-dc-main shadow-2xl">
                <div className="space-y-2 p-4 text-sm text-dc-soft">
                    <p className="flex items-center gap-2 text-lg text-dc-bright">
                        <Megaphone className="size-5 text-dc-red" aria-hidden />
                        お知らせとして出しますか？
                    </p>
                    <p>この書き込みはサイトの全員に公開されます。</p>
                    <p>
                        サイトのメンバー全員に、プッシュとメールで届きます。
                        {state.everyoneGroup ? `このチャンネルに入っていない人にも読めるよう、#${state.everyoneGroup} に写します。` : ''}
                    </p>
                    {quota && (
                        <p className={left > 0 ? 'text-dc-text' : 'text-dc-red'}>
                            {left > 0
                                ? `今日あと${quota.todayLeft}回・今月あと${quota.monthLeft}回（1日${quota.daily}回・1か月${quota.monthly}回まで、サイト全体で）`
                                : `出せる回数の上限に達しています（1日${quota.daily}回・1か月${quota.monthly}回まで）。ふつうの書き込みとしては出せます`}
                        </p>
                    )}
                </div>
                <div className="flex flex-wrap justify-end gap-2 rounded-b-lg bg-dc-side p-3">
                    <button type="button" onClick={onClose} className="rounded px-4 py-2 text-sm text-dc-text hover:underline">
                        キャンセル
                    </button>
                    <button type="button" onClick={onPlain} className="rounded bg-dc-hover px-4 py-2 text-sm text-dc-bright hover:brightness-110">
                        ふつうに出す
                    </button>
                    {left > 0 && (
                        <button ref={ok} type="button" onClick={onAnnounce} className="rounded bg-dc-red px-4 py-2 text-sm text-dc-bright hover:brightness-110">
                            お知らせとして出す
                        </button>
                    )}
                </div>
            </div>
        </>
    );
}

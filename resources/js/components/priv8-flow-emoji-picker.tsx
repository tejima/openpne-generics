import { Search, X } from 'lucide-react';
import type { CSSProperties } from 'react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';

/**
 * priv8: Flow のリアクションの絵文字を全部から選ぶ一覧（priv8-flow-emoji-picker、2026-12-23）。
 * Discord と同じく、上に検索、「よく使う」、グループごとの並び、下に乗せた絵文字の名前。
 * 一覧（resources/js/data/priv8-reaction-emoji.json、日本語と英語の名前・検索語）は開いたときに読む（別のファイルに分ける）。
 * 受け付けるのはサーバーも同じ一覧（App\Features\Priv8Flow\ReactionEmoji）。
 */
export interface EmojiGroup {
    name: string;
    /** [絵文字, 日本語の名前, 検索語（小文字、空白区切り。「名前 | タグ」）] */
    emoji: [string, string, string][];
}

let loaded: Promise<EmojiGroup[]> | null = null;
export function loadEmoji(): Promise<EmojiGroup[]> {
    loaded ??= import('@/data/priv8-reaction-emoji.json').then((m) => (m.default as unknown as { groups: EmojiGroup[] }).groups);
    return loaded;
}

const RECENT_KEY = 'priv8-flow-emoji-recent';
const RECENT_MAX = 24;

/** よく使う絵文字（この端末で最近付けた順）。足りない分はサイトの決まった絵文字で埋める */
export function recentEmoji(fallback: string[] = []): string[] {
    let saved: string[] = [];
    try {
        const raw: unknown = JSON.parse(window.localStorage.getItem(RECENT_KEY) ?? '[]');
        if (Array.isArray(raw)) saved = raw.filter((v): v is string => typeof v === 'string');
    } catch {
        // 読めなければ無いことにする
    }
    return [...new Set([...saved, ...fallback])].slice(0, RECENT_MAX);
}

export function rememberEmoji(emoji: string): void {
    try {
        const next = [emoji, ...recentEmoji().filter((e) => e !== emoji)].slice(0, RECENT_MAX);
        window.localStorage.setItem(RECENT_KEY, JSON.stringify(next));
    } catch {
        // 覚えられなくても付けるのは続ける
    }
}

/** カタカナをひらがなにそろえ、小文字にする（「スマイル」でも「すまいる」でも当たるように） */
export function normalizeQuery(text: string): string {
    return text.toLowerCase().replace(/[ァ-ヶ]/g, (c) => String.fromCharCode(c.charCodeAt(0) - 0x60));
}

/**
 * 空白で区切ったすべての語が、名前か検索語に含まれるもの。並びは、語がまるごと名前・検索語の一つに当たるもの、
 * 語の頭に当たるもの、途中に当たるものの順（同じ順位の中は一覧の順）。
 */
export function searchEmoji(groups: EmojiGroup[], query: string): [string, string, string][] {
    const words = normalizeQuery(query).split(/\s+/).filter(Boolean);
    if (words.length === 0) return [];
    const scored: { row: [string, string, string]; score: number; at: number }[] = [];
    let at = 0;
    for (const g of groups) {
        for (const row of g.emoji) {
            at++;
            if (row[0] === query.trim()) {
                scored.push({ row, score: -1, at });
                continue;
            }
            // 検索語は「名前 | タグ」。名前の語・タグの語に分ける
            const [named = '', tagged = ''] = normalizeQuery(row[2]).split(' | ');
            const nameTerms = [normalizeQuery(row[1]), ...named.split(' ')];
            const terms = [...nameTerms, ...tagged.split(' ')];
            const heads = (t: string, w: string) => t.startsWith(w) || t.split(/[_\s-]/).some((p) => p.startsWith(w));
            let score = 0;
            let ok = true;
            for (const w of words) {
                if (nameTerms.some((t) => t === w)) continue;
                if (terms.some((t) => t === w)) score = Math.max(score, 1);
                else if (terms.some((t) => heads(t, w))) score = Math.max(score, 2);
                else if (terms.some((t) => t.includes(w))) score = 3;
                else {
                    ok = false;
                    break;
                }
            }
            if (ok) scored.push({ row, score, at });
        }
    }
    return scored.sort((x, y) => x.score - y.score || x.at - y.at).map((s) => s.row);
}

const PANEL_W = 360;
const PANEL_H = 420;

export function EmojiPicker({
    anchor,
    vocabulary,
    chosen,
    onPick,
    onClose,
}: {
    /** 開いたボタンの位置。そのそばに出す（狭い画面では下から出す） */
    anchor: DOMRect | null;
    /** サイトの決まった絵文字（「よく使う」を埋める） */
    vocabulary: string[];
    /** もう自分が付けている絵文字（印を付ける） */
    chosen: string[];
    onPick: (emoji: string) => void;
    onClose: () => void;
}) {
    const [groups, setGroups] = useState<EmojiGroup[] | null>(null);
    const [query, setQuery] = useState('');
    const [hover, setHover] = useState<{ emoji: string; name: string } | null>(null);
    const input = useRef<HTMLInputElement>(null);
    const scroller = useRef<HTMLDivElement>(null);
    const recent = useMemo(() => recentEmoji(vocabulary), [vocabulary]);
    const names = useMemo(() => new Map(groups?.flatMap((g) => g.emoji.map((r) => [r[0], r[1]] as const)) ?? []), [groups]);
    const found = useMemo(() => (groups && query.trim() ? searchEmoji(groups, query) : null), [groups, query]);
    const mine = new Set(chosen);

    useEffect(() => {
        let alive = true;
        void loadEmoji().then((g) => alive && setGroups(g));
        // スマホは開いたとたんにキーボードを出さない（探すときは検索欄を押す）
        if (window.innerWidth >= 640) input.current?.focus();
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                onClose();
            }
        };
        window.addEventListener('keydown', onKey, true);
        return () => {
            alive = false;
            window.removeEventListener('keydown', onKey, true);
        };
    }, [onClose]);

    const pick = (emoji: string) => {
        rememberEmoji(emoji);
        onPick(emoji);
        onClose();
    };

    const narrow = typeof window !== 'undefined' && window.innerWidth < 640;
    // 開いたボタンの右端にそろえ、下に入らなければ上に出す（位置は CSS の変数で渡す）
    const pos = (() => {
        if (narrow || !anchor) return null;
        const left = Math.max(8, Math.min(anchor.right - PANEL_W, window.innerWidth - PANEL_W - 8));
        const below = anchor.bottom + 6;
        const top = below + PANEL_H <= window.innerHeight - 8 ? below : Math.max(8, anchor.top - PANEL_H - 6);
        return { left, top };
    })();

    const cell = (emoji: string, name: string) => (
        <button
            key={emoji}
            type="button"
            onClick={() => pick(emoji)}
            onMouseEnter={() => setHover({ emoji, name })}
            onFocus={() => setHover({ emoji, name })}
            aria-label={name ? `${name}（${emoji}）` : emoji}
            title={name}
            aria-pressed={mine.has(emoji)}
            className={`flex size-9 items-center justify-center rounded text-2xl leading-none hover:bg-dc-hover focus-visible:bg-dc-hover focus-visible:outline-none ${mine.has(emoji) ? 'bg-dc-blurple-soft' : ''}`}
        >
            {emoji}
        </button>
    );

    const grid = (rows: [string, string, string][] | string[]) => (
        <div className="grid grid-cols-[repeat(auto-fill,2.25rem)] justify-between gap-0.5">
            {rows.map((r) => (typeof r === 'string' ? cell(r, names.get(r) ?? '') : cell(r[0], r[1])))}
        </div>
    );

    const jump = (i: number) => {
        const el = scroller.current?.querySelector(`[data-group="${i}"]`);
        if (el instanceof HTMLElement && scroller.current) scroller.current.scrollTop = el.offsetTop - 4;
    };

    return createPortal(
        <div className="priv8-flow-theme">
            <button type="button" aria-label="絵文字の一覧を閉じる" onClick={onClose} className={`fixed inset-0 z-40 cursor-default ${!pos ? 'bg-dc-rail/60' : ''}`} />
            <div
                role="dialog"
                aria-label="リアクションの絵文字を選ぶ"
                style={pos ? ({ '--flow-emoji-left': `${pos.left}px`, '--flow-emoji-top': `${pos.top}px` } as CSSProperties) : undefined}
                className={`fixed z-50 flex flex-col overflow-hidden border border-dc-edge bg-dc-side text-dc-text shadow-2xl ${!pos ? 'inset-x-0 bottom-0 h-[70vh] rounded-t-2xl' : 'top-(--flow-emoji-top) left-(--flow-emoji-left) h-[420px] w-[360px] rounded-lg'}`}
            >
                <div className="flex items-center gap-2 border-b border-dc-edge p-2">
                    <label className="flex min-w-0 flex-1 items-center gap-2 rounded bg-dc-rail px-2">
                        <Search className="size-4 shrink-0 text-dc-muted" aria-hidden />
                        <input
                            ref={input}
                            type="search"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter' && found && found[0]) {
                                    e.preventDefault();
                                    pick(found[0][0]);
                                }
                            }}
                            placeholder="絵文字を探す（例: 笑う、heart）"
                            aria-label="絵文字を探す"
                            className="h-8 min-w-0 flex-1 bg-transparent text-sm text-dc-bright outline-none placeholder:text-dc-muted"
                        />
                    </label>
                    <button type="button" onClick={onClose} aria-label="閉じる" className="rounded p-1 text-dc-muted hover:text-dc-bright">
                        <X className="size-5" aria-hidden />
                    </button>
                </div>
                {groups && !found && (
                    <div className="flex shrink-0 gap-0.5 overflow-x-auto border-b border-dc-edge px-2 py-1" role="tablist" aria-label="絵文字のグループ">
                        {groups.map((g, i) => (
                            <button key={g.name} type="button" onClick={() => jump(i)} title={g.name} aria-label={g.name} className="rounded p-1 text-lg leading-none opacity-80 hover:bg-dc-hover hover:opacity-100">
                                {g.emoji[0]?.[0]}
                            </button>
                        ))}
                    </div>
                )}
                <div ref={scroller} className="relative min-h-0 flex-1 overflow-y-auto p-2">
                    {!groups ? (
                        <p className="p-4 text-center text-sm text-dc-muted">読み込んでいます…</p>
                    ) : found ? (
                        found.length > 0 ? (
                            grid(found)
                        ) : (
                            <p className="p-4 text-center text-sm text-dc-muted">「{query}」に合う絵文字はありません</p>
                        )
                    ) : (
                        <>
                            {recent.length > 0 && (
                                <section className="mb-2">
                                    <h3 className="px-1 pb-1 text-xs text-dc-muted">よく使う</h3>
                                    {grid(recent)}
                                </section>
                            )}
                            {groups.map((g, i) => (
                                <section key={g.name} data-group={i} className="mb-2">
                                    <h3 className="sticky top-0 z-10 bg-dc-side px-1 py-1 text-xs text-dc-muted">{g.name}</h3>
                                    {grid(g.emoji)}
                                </section>
                            ))}
                        </>
                    )}
                </div>
                <div className="flex h-11 shrink-0 items-center gap-2 border-t border-dc-edge bg-dc-rail px-3 text-sm" aria-live="polite">
                    {hover ? (
                        <>
                            <span className="text-2xl leading-none">{hover.emoji}</span>
                            <span className="truncate text-dc-bright">{hover.name}</span>
                        </>
                    ) : (
                        <span className="text-dc-muted">{groups ? `${groups.reduce((n, g) => n + g.emoji.length, 0)} 個から選べます` : ''}</span>
                    )}
                </div>
            </div>
        </div>,
        document.body,
    );
}

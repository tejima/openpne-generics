import { router, usePage } from '@inertiajs/react';
import type { Editor } from '@tiptap/core';
import { useCallback, useEffect, useLayoutEffect, useRef, useState, type CSSProperties, type MouseEvent as ReactMouseEvent, type ReactNode } from 'react';
import { createPortal, flushSync } from 'react-dom';
import { StockContent, STOCK_NARROW_QUERY } from '@/components/priv8-stock-shell';
import { groupTagCandidates, type GroupTagGroup } from '@/lib/group-tags';
import { candidatesUrlFor } from '@/lib/mention-candidates-url';
import { kitMembersEndpoint } from '@/lib/priv8-kit';
import { stockTrigger, stockUrl } from '@/lib/priv8-stock-format';
import { serializeDoc, snapshotBlocks, type StockJsonNode } from '@/lib/priv8-wikitext-serialize';
import type { PageProps } from '@/types';
import type { StockPageRef } from './types';
import { createStockEditor, insertImages, type StockEditModelResponse } from './visual-editor';

/**
 * priv8: Stock の見たまま編集（priv8-stock-visual-edit、2026-12-15）。目標は「編集を押したときのショックを無くす」:
 * 1. 待ち: ページを読んでいる間に、編集の部品と中身を裏で読み、組み立てておく（押した瞬間に書ける）
 * 2. 描き直し: 閲覧と同じ HTML を並べた編集欄を作っておき、押したら差し替えるだけ（見た目は変わらない）
 * 3. スクロール: 位置は動かさない。押したところ（ダブルクリック）か、画面の一番上の段落にカーソルを置く
 * 4. 道具の帯: タブの段と同じ高さのところに出す（本文を押し下げない）
 * 5. ダイアログ: 出さない。要約・保存・やめるも同じ帯の中
 * 6. 画面の遷移: しない。URL だけ ?veaction=edit にする（Wikipedia と同じ書き方）
 */

type Phase = 'idle' | 'loading' | 'ready' | 'unavailable';

export interface VisualEditState {
    /** 編集中か */
    editing: boolean;
    /** 「編集」を押した（押した場所があればそこにカーソル） */
    start: (point?: { x: number; y: number }) => void;
    /** タブの段に出す道具の帯（編集中だけ） */
    toolbar: ReactNode;
    /** 本文（閲覧の本文か、編集欄） */
    body: ReactNode;
    /** 見たまま編集が使えるか（使えないページはソースの編集へ） */
    available: boolean;
}

export function useVisualEdit({ page, html, enabled }: { page: StockPageRef; html: string; enabled: boolean }): VisualEditState {
    const [phase, setPhase] = useState<Phase>('idle');
    const [editing, setEditing] = useState(false);
    const [status, setStatus] = useState<string | null>(null);
    const [summary, setSummary] = useState('');
    const [saving, setSaving] = useState(false);
    const [dirty, setDirty] = useState(false);
    const [version, setVersion] = useState(0);
    const model = useRef<StockEditModelResponse | null>(null);
    const editor = useRef<Editor | null>(null);
    const host = useRef<HTMLDivElement | null>(null);
    const initial = useRef<Map<number, string>>(new Map());
    const slot = useRef<HTMLDivElement>(null);
    const pending = useRef<{ x: number; y: number } | null | undefined>(undefined);

    const build = useCallback(() => {
        const m = model.current;
        if (!m) return;
        editor.current?.destroy();
        const el = document.createElement('div');
        host.current = el;
        const e = createStockEditor({ model: m, title: page.title, element: el, onStatus: setStatus, onChange: () => setDirty(true) });
        editor.current = e;
        initial.current = snapshotBlocks(e.getJSON() as StockJsonNode);
        setDirty(false);
        setVersion((v) => v + 1);
    }, [page.title]);

    // 1. 読んでいる間に、裏で中身を読んで組み立てておく
    const phaseRef = useRef<Phase>('idle');
    phaseRef.current = phase;
    const load = useCallback(async () => {
        if (phaseRef.current !== 'idle') return;
        phaseRef.current = 'loading';
        setPhase('loading');
        try {
            const response = await fetch(`/stock-api/edit?title=${encodeURIComponent(page.title)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!response.ok) {
                setPhase('unavailable');
                return;
            }
            model.current = (await response.json()) as StockEditModelResponse;
            build();
            setPhase('ready');
        } catch {
            setPhase('unavailable');
        }
    }, [page.title, build]);

    useEffect(() => {
        if (!enabled) return;
        const hasIdle = 'requestIdleCallback' in window;
        const timer = hasIdle ? window.requestIdleCallback(() => void load(), { timeout: 1500 }) : window.setTimeout(() => void load(), 300);
        return () => (hasIdle ? window.cancelIdleCallback(timer) : window.clearTimeout(timer));
        // 一度だけ
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [enabled]);

    useEffect(() => () => editor.current?.destroy(), []);

    // 2・3. 差し替えて、カーソルを置く（スクロールは動かさない）
    const enter = useCallback((point: { x: number; y: number } | null) => {
        const e = editor.current;
        if (!e || !host.current) return;
        let scrollY = window.scrollY;
        // スマートフォンの幅では読む画面の節が畳まれていて、編集欄はすべて開いている。押した場所（なければ画面の上）の節の見出しを、同じ高さに合わせる
        let anchor: { id: string; top: number } | null = null;
        if (window.matchMedia(STOCK_NARROW_QUERY).matches) {
            const reading = document.querySelector('.stock-reading .mw-parser-output');
            const probeY = point?.y ?? 96;
            let target: Element | null = null;
            for (const el of Array.from(reading?.children ?? [])) {
                const r = el.getBoundingClientRect();
                if (r.height === 0) continue;
                if (r.top > probeY) break;
                if (el.tagName === 'H2' && el.id) target = el;
            }
            if (target) anchor = { id: target.id, top: target.getBoundingClientRect().top };
        }
        // 道具の帯をタブの段とぴったり同じ高さにする（本文を1px も動かさない）
        const tabs = document.querySelector('.stock-tabs');
        if (tabs) document.querySelector<HTMLElement>('.priv8-stock')?.style.setProperty('--stock-tabs-height', `${tabs.getBoundingClientRect().height}px`);
        flushSync(() => setEditing(true));
        e.setEditable(true);
        if (anchor) {
            const h = e.view.dom.querySelector(`h2[id="${CSS.escape(anchor.id)}"]`);
            if (h) {
                scrollY = window.scrollY + h.getBoundingClientRect().top - anchor.top;
                window.scrollTo({ top: scrollY });
            }
        }
        const view = e.view;
        const rect = view.dom.getBoundingClientRect();
        const at = point ?? { x: rect.left + Math.min(40, rect.width / 2), y: Math.max(rect.top + 4, 96) };
        const found = view.posAtCoords({ left: at.x, top: at.y });
        let pos = found?.pos ?? 1;
        const $pos = e.state.doc.resolve(Math.min(pos, e.state.doc.content.size));
        if (!$pos.parent.isTextblock) {
            pos = findTextNear(e, pos);
        }
        e.chain().setTextSelection(pos).focus(undefined, { scrollIntoView: false }).run();
        window.scrollTo({ top: scrollY });
        window.history.replaceState(window.history.state, '', `${page.url}?veaction=edit`);
    }, [page.url]);

    const start = useCallback(
        (point?: { x: number; y: number }) => {
            if (phase === 'ready') {
                enter(point ?? null);
            } else if (phase === 'unavailable') {
                router.visit(`${page.url}?action=edit`);
            } else {
                // 読み終わる前に押された: 読み終わったらすぐ入る
                pending.current = point ?? null;
                void load();
            }
        },
        [phase, enter, load, page.url],
    );

    useEffect(() => {
        if (phase === 'ready' && pending.current !== undefined) {
            const p = pending.current;
            pending.current = undefined;
            enter(p);
        }
        if (phase === 'unavailable' && pending.current !== undefined) {
            pending.current = undefined;
            router.visit(`${page.url}?action=edit`);
        }
    }, [phase, enter, page.url]);

    // ?veaction=edit で開いたら、読み終わったらすぐ編集に入る
    useEffect(() => {
        if (enabled && new URLSearchParams(window.location.search).get('veaction') === 'edit') {
            pending.current = null;
            void load();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [enabled]);

    // 編集欄を、本文の場所に差し込む
    useLayoutEffect(() => {
        if (editing && slot.current && host.current && host.current.parentElement !== slot.current) {
            slot.current.append(host.current);
        }
    }, [editing, version]);

    const stop = useCallback(() => {
        flushSync(() => setEditing(false));
        setStatus(null);
        setSummary('');
        build();
        window.history.replaceState(window.history.state, '', page.url);
    }, [build, page.url]);

    const save = useCallback(() => {
        const e = editor.current;
        const m = model.current;
        if (!e || !m) return;
        const content = serializeDoc(e.getJSON() as StockJsonNode, m, initial.current);
        if (content.trimEnd() === m.content.trimEnd()) {
            stop();
            return;
        }
        setSaving(true);
        setStatus(null);
        router.post(
            page.url,
            { content, summary, baseRevisionId: m.revisionId, scope: m.scope },
            {
                preserveScroll: true,
                onSuccess: () => {
                    // 保存した版の本文に戻り、次の編集のために裏で読み直す
                    flushSync(() => setEditing(false));
                    setSummary('');
                    editor.current?.destroy();
                    editor.current = null;
                    model.current = null;
                    phaseRef.current = 'idle';
                    setPhase('idle');
                    void load();
                },
                onError: (errors) => setStatus(Object.values(errors)[0] ?? '保存できませんでした。'),
                onFinish: () => setSaving(false),
            },
        );
    }, [page.url, summary, stop, load]);

    // 書きかけのまま離れようとしたら確かめる
    useEffect(() => {
        if (!editing || !dirty || saving) return;
        const onBeforeUnload = (ev: BeforeUnloadEvent) => ev.preventDefault();
        window.addEventListener('beforeunload', onBeforeUnload);
        return () => window.removeEventListener('beforeunload', onBeforeUnload);
    }, [editing, dirty, saving]);

    // Ctrl+S で保存、Esc で（何も直していなければ）やめる
    useEffect(() => {
        if (!editing) return;
        const onKey = (ev: KeyboardEvent) => {
            if ((ev.ctrlKey || ev.metaKey) && ev.key === 's') {
                ev.preventDefault();
                save();
            } else if (
                // Esc は保存して抜ける（履歴をすべて残すので、取り消しではなく保存でよい。2026-12-16）。
                // 日本語の変換中、リンクの欄・候補・「ソースで直す」の中の Esc は、それぞれの取り消しに使う
                ev.key === 'Escape' &&
                !ev.isComposing &&
                ev.keyCode !== 229 &&
                !(ev.target as HTMLElement).closest('.stock-raw-source, .stock-picker, .stock-visual-link')
            ) {
                ev.preventDefault();
                save();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [editing, save]);

    const toSource = () => {
        const e = editor.current;
        const m = model.current;
        if (e && m && dirty) {
            sessionStorage.setItem(`priv8-stock-draft:${page.title}`, JSON.stringify({ base: m.revisionId, content: serializeDoc(e.getJSON() as StockJsonNode, m, initial.current) }));
        }
        setDirty(false);
        router.visit(`${page.url}?action=edit`);
    };

    const toolbar = editing && editor.current ? (
        <StockVisualToolbar
            key={version}
            editor={editor.current}
            summary={summary}
            onSummary={setSummary}
            saving={saving}
            status={status}
            onSave={save}
            onCancel={stop}
            onSource={toSource}
            onImages={(files) => editor.current && void insertImages(editor.current, files, null, setStatus)}
        />
    ) : null;

    const body = (
        <>
            <div
                className="stock-reading"
                hidden={editing}
                onDoubleClick={(ev) => {
                    if (!enabled || phase === 'unavailable' || (ev.target as HTMLElement).closest('a, button, input, img')) return;
                    start({ x: ev.clientX, y: ev.clientY });
                }}
            >
                <StockContent html={html} collapsible />
            </div>
            {editing && (
                <>
                    <div ref={slot} />
                    {model.current?.tail ? <div className="mw-parser-output" dangerouslySetInnerHTML={{ __html: model.current.tail }} /> : null}
                    {editor.current && <StockVisualPicker key={version} editor={editor.current} />}
                </>
            )}
        </>
    );

    return { editing, start, toolbar, body, available: enabled && phase !== 'unavailable' };
}

function findTextNear(editor: Editor, pos: number): number {
    let best = 1;
    let bestDist = Infinity;
    editor.state.doc.descendants((node, p) => {
        if (node.isTextblock) {
            const d = Math.abs(p - pos);
            if (d < bestDist) {
                best = p + 1;
                bestDist = d;
            }
            return false;
        }
        return true;
    });
    return best;
}

/** 4・5. タブの段に出す道具の帯（書式・リンク・画像・要約・保存・やめる） */
function StockVisualToolbar({
    editor,
    summary,
    onSummary,
    saving,
    status,
    onSave,
    onCancel,
    onSource,
    onImages,
}: {
    editor: Editor;
    summary: string;
    onSummary: (v: string) => void;
    saving: boolean;
    status: string | null;
    onSave: () => void;
    onCancel: () => void;
    onSource: () => void;
    onImages: (files: File[]) => void;
}) {
    const [, force] = useState(0);
    const [linking, setLinking] = useState<string | null>(null);
    const file = useRef<HTMLInputElement>(null);

    useEffect(() => {
        const update = () => force((n) => n + 1);
        editor.on('transaction', update);
        return () => {
            editor.off('transaction', update);
        };
    }, [editor]);

    const level = ([2, 3, 4, 5] as const).find((l) => editor.isActive('heading', { level: l })) ?? 0;
    const keep = (e: ReactMouseEvent) => e.preventDefault();

    const applyLink = () => {
        const v = (linking ?? '').trim();
        if (v === '') {
            editor.chain().focus().unsetLink().run();
        } else {
            const href = /^(https?:)?\/\//i.test(v) ? v : stockUrl(v);
            if (editor.state.selection.empty) {
                editor.chain().focus().insertContent({ type: 'text', text: v, marks: [{ type: 'link', attrs: { href } }] }).run();
            } else {
                editor.chain().focus().extendMarkRange('link').setLink({ href }).run();
            }
        }
        setLinking(null);
    };

    const startLink = () => {
        const href = editor.getAttributes('link').href as string | undefined;
        const current = href ? (/^\/stock\//.test(href) ? decodeURIComponent(href.slice('/stock/'.length).replace(/\?.*$/, '')).replace(/_/g, ' ') : href) : editor.state.doc.textBetween(editor.state.selection.from, editor.state.selection.to);
        setLinking(current);
    };

    useEffect(() => {
        const onKey = (ev: KeyboardEvent) => {
            if ((ev.ctrlKey || ev.metaKey) && ev.key === 'k') {
                ev.preventDefault();
                startLink();
            }
        };
        editor.view.dom.addEventListener('keydown', onKey);
        return () => editor.view.dom.removeEventListener('keydown', onKey);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [editor]);

    return (
        <div className="stock-visual-toolbar" role="toolbar" aria-label="編集の道具">
            {linking !== null ? (
                <div className="stock-visual-link">
                    <input
                        autoFocus
                        value={linking}
                        placeholder="ページ名か URL"
                        aria-label="リンク先"
                        onChange={(e) => setLinking(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                applyLink();
                            } else if (e.key === 'Escape') {
                                e.preventDefault();
                                setLinking(null);
                                editor.commands.focus();
                            }
                        }}
                    />
                    <button type="button" className="stock-button-primary" onClick={applyLink}>
                        リンク
                    </button>
                    {editor.isActive('link') && (
                        <button type="button" onClick={() => (editor.chain().focus().extendMarkRange('link').unsetLink().run(), setLinking(null))}>
                            外す
                        </button>
                    )}
                    <button type="button" onClick={() => (setLinking(null), editor.commands.focus())}>
                        やめる
                    </button>
                </div>
            ) : (
                <div className="stock-visual-tools">
                    <select
                        aria-label="段落の種類"
                        value={level}
                        onChange={(e) => {
                            const l = Number(e.target.value) as 0 | 2 | 3 | 4 | 5;
                            if (l === 0) editor.chain().focus().setParagraph().run();
                            else editor.chain().focus().setHeading({ level: l }).run();
                        }}
                    >
                        <option value={0}>段落</option>
                        <option value={2}>見出し</option>
                        <option value={3}>小見出し</option>
                        <option value={4}>小見出し 2</option>
                        <option value={5}>小見出し 3</option>
                    </select>
                    <ToolButton label="太字" active={editor.isActive('bold')} onMouseDown={keep} onClick={() => editor.chain().focus().toggleBold().run()}>
                        <b>B</b>
                    </ToolButton>
                    <ToolButton label="斜体" active={editor.isActive('italic')} onMouseDown={keep} onClick={() => editor.chain().focus().toggleItalic().run()}>
                        <i>I</i>
                    </ToolButton>
                    <ToolButton label="リンク（Ctrl+K）" active={editor.isActive('link')} onMouseDown={keep} onClick={startLink}>
                        リンク
                    </ToolButton>
                    <ToolButton label="箇条書き" active={editor.isActive('bulletList')} onMouseDown={keep} onClick={() => editor.chain().focus().toggleBulletList().run()}>
                        ・
                    </ToolButton>
                    <ToolButton label="番号付きの箇条書き" active={editor.isActive('orderedList')} onMouseDown={keep} onClick={() => editor.chain().focus().toggleOrderedList().run()}>
                        1.
                    </ToolButton>
                    <ToolButton label="画像（貼り付け・ドラッグでも入ります）" active={false} onMouseDown={keep} onClick={() => file.current?.click()}>
                        画像
                    </ToolButton>
                    <ToolButton label="表を入れる" active={editor.isActive('table')} onMouseDown={keep} onClick={() => editor.chain().focus().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run()}>
                        表
                    </ToolButton>
                    {/* 表の中にいるときだけ：行・列の足し引き（2026-12-19） */}
                    {editor.isActive('table') && (
                        <span className="stock-visual-table-tools" role="group" aria-label="表">
                            <input
                                className="stock-visual-table-caption"
                                placeholder="表見出し"
                                aria-label="表見出し"
                                value={String(editor.getAttributes('table').stockCaption ?? '')}
                                onChange={(e) => editor.commands.updateAttributes('table', { stockCaption: e.target.value, stockCaptionText: e.target.value })}
                            />
                            <ToolButton label="下に行を足す" active={false} onMouseDown={keep} onClick={() => editor.chain().focus().addRowAfter().run()}>
                                行＋
                            </ToolButton>
                            <ToolButton label="行を消す" active={false} onMouseDown={keep} onClick={() => editor.chain().focus().deleteRow().run()}>
                                行−
                            </ToolButton>
                            <ToolButton label="右に列を足す" active={false} onMouseDown={keep} onClick={() => editor.chain().focus().addColumnAfter().run()}>
                                列＋
                            </ToolButton>
                            <ToolButton label="列を消す" active={false} onMouseDown={keep} onClick={() => editor.chain().focus().deleteColumn().run()}>
                                列−
                            </ToolButton>
                            <ToolButton label="見出しの行にする・戻す" active={false} onMouseDown={keep} onClick={() => editor.chain().focus().toggleHeaderRow().run()}>
                                見出し行
                            </ToolButton>
                            <ToolButton label="表を消す" active={false} onMouseDown={keep} onClick={() => editor.chain().focus().deleteTable().run()}>
                                表を消す
                            </ToolButton>
                        </span>
                    )}
                    <input
                        ref={file}
                        type="file"
                        accept="image/*"
                        multiple
                        hidden
                        onChange={(e) => {
                            const files = Array.from(e.target.files ?? []);
                            e.target.value = '';
                            if (files.length) onImages(files);
                        }}
                    />
                    <button type="button" className="stock-visual-source" onClick={onSource}>
                        ソースを編集
                    </button>
                </div>
            )}
            {createPortal(<StockCornerSave saving={saving} onSave={onSave} />, document.body)}
            <div className="stock-visual-save">
                {status && <span className="stock-visual-status">{status}</span>}
                <input className="stock-visual-summary" value={summary} onChange={(e) => onSummary(e.target.value)} placeholder="編集の要約（なくてよい）" aria-label="編集内容の要約" maxLength={500} />
                <button type="button" onClick={onCancel} disabled={saving}>
                    やめる
                </button>
                <button type="button" className="stock-button-primary" onClick={onSave} disabled={saving}>
                    {saving ? '保存中…' : '保存'}
                </button>
            </div>
        </div>
    );
}

/**
 * 編集中だと一目でわかるように、画面の右上の角に青い三角の「保存」を浮かせておく。
 * スマートフォン（とくに iPhone のキーボードを出している間・拡大している間）は position: fixed が見えている範囲に付いてこないので、
 * visualViewport に合わせて置き直す。
 */
function StockCornerSave({ saving, onSave }: { saving: boolean; onSave: () => void }) {
    const ref = useRef<HTMLButtonElement>(null);
    useEffect(() => {
        const vv = window.visualViewport;
        const el = ref.current;
        if (!vv || !el) return;
        let frame = 0;
        const place = () => {
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(() => {
                const layoutWidth = document.documentElement.clientWidth;
                el.style.setProperty('--stock-vv-top', `${Math.max(0, vv.offsetTop)}px`);
                el.style.setProperty('--stock-vv-right', `${Math.max(0, layoutWidth - vv.offsetLeft - vv.width)}px`);
                el.style.setProperty('--stock-vv-scale', String(1 / vv.scale));
            });
        };
        place();
        vv.addEventListener('resize', place);
        vv.addEventListener('scroll', place);
        window.addEventListener('scroll', place, { passive: true });
        return () => {
            cancelAnimationFrame(frame);
            vv.removeEventListener('resize', place);
            vv.removeEventListener('scroll', place);
            window.removeEventListener('scroll', place);
        };
    }, []);
    return (
        <button ref={ref} type="button" className="stock-corner-save" onClick={onSave} disabled={saving} aria-label="保存する（編集中）" title="保存（Ctrl+S・Esc）">
            <span>{saving ? '保存中' : '保存'}</span>
        </button>
    );
}

function ToolButton({ label, active, onClick, onMouseDown, children }: { label: string; active: boolean; onClick: () => void; onMouseDown: (e: ReactMouseEvent) => void; children: ReactNode }) {
    return (
        <button type="button" title={label} aria-label={label} aria-pressed={active} className={active ? 'is-active' : ''} onMouseDown={onMouseDown} onClick={onClick}>
            {children}
        </button>
    );
}

interface Candidate {
    key: string;
    label: string;
    detail: string;
    insert: () => void;
}

interface MemberCandidate {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
}

function escapeHtml(s: string): string {
    return s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c] ?? c);
}

/** 見たまま編集の「@」「#」「[[」の候補（ソースの編集と同じ候補を、見たままの形で入れる） */
function StockVisualPicker({ editor }: { editor: Editor }) {
    const { groupTags } = usePage<PageProps & { groupTags?: GroupTagGroup[] }>().props;
    const [trigger, setTrigger] = useState<{ kind: '@' | '#' | '[['; query: string; from: number; to: number } | null>(null);
    const [items, setItems] = useState<Candidate[]>([]);
    const [active, setActive] = useState(0);
    const [pos, setPos] = useState<{ left: number; top: number } | null>(null);
    const state = useRef({ items, active, open: false });
    state.current = { items, active, open: items.length > 0 && trigger !== null };

    useEffect(() => {
        const update = () => {
            const { selection } = editor.state;
            if (!selection.empty || !selection.$from.parent.isTextblock) {
                setTrigger(null);
                return;
            }
            const $from = selection.$from;
            const before = $from.parent.textBetween(0, $from.parentOffset, undefined, '￼');
            // 見たまま編集には行頭の # の書き方が無いので、行頭でも候補を出す
            const t = stockTrigger(` ${before}`);
            if (!t) {
                setTrigger(null);
                return;
            }
            const from = $from.start() + t.from - 1;
            setTrigger({ kind: t.kind, query: t.query, from, to: $from.pos });
            const c = editor.view.coordsAtPos(from);
            setPos({ left: c.left, top: c.bottom + 4 });
        };
        editor.on('selectionUpdate', update);
        editor.on('update', update);
        editor.on('blur', () => setTrigger(null));
        return () => {
            editor.off('selectionUpdate', update);
            editor.off('update', update);
        };
    }, [editor]);

    useEffect(() => {
        if (!trigger) {
            setItems([]);
            return;
        }
        const controller = new AbortController();
        const { kind, query, from, to } = trigger;
        const replace = (content: object[]) => {
            editor.chain().focus().deleteRange({ from, to }).insertContent(content).run();
            setTrigger(null);
        };
        const timer = window.setTimeout(async () => {
            const out: Candidate[] = [];
            const get = async <T,>(url: string): Promise<T | null> => {
                try {
                    const r = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal });
                    return r.ok ? ((await r.json()) as T) : null;
                } catch {
                    return null;
                }
            };
            if (kind === '@') {
                const body = await get<{ candidates?: MemberCandidate[] }>(candidatesUrlFor(kitMembersEndpoint(), query));
                for (const m of body?.candidates ?? []) {
                    const avatar = m.imageUrl
                        ? `<img src="${escapeHtml(m.imageUrl)}" alt="" class="stock-avatar">`
                        : `<span class="stock-avatar" style="background:${escapeHtml(m.avatarColor ?? '#a2a9b1')}">${escapeHtml(Array.from(m.name)[0] ?? '')}</span>`;
                    out.push({
                        key: `m${m.id}`,
                        label: `@${m.name}`,
                        detail: 'メンバー',
                        insert: () =>
                            replace([
                                { type: 'stockAtom', attrs: { src: `[[利用者:${m.id}|@${m.name}]]`, html: `<a class="stock-mention" href="/m${m.id}">${avatar}@${escapeHtml(m.name)}</a>` } },
                                { type: 'text', text: ' ' },
                            ]),
                    });
                }
            }
            if (kind === '#') {
                // グループは # の候補の決まり（以前の名前・一覧に出さないグループ・ページ・メンバーを除く）で
                for (const g of groupTagCandidates((groupTags ?? []).filter((g) => !g.marker && !g.href), query)) {
                    out.push({
                        key: `g${g.id}`,
                        label: `#${g.name}`,
                        detail: 'グループ',
                        insert: () =>
                            replace([
                                { type: 'stockAtom', attrs: { src: `[[グループ:${g.id}|#${g.name}]]`, html: `<a class="stock-group" href="/g${g.id}">#${escapeHtml(g.name)}</a>` } },
                                { type: 'text', text: ' ' },
                            ]),
                    });
                }
            }
            if (kind === '#' || kind === '[[') {
                const pages = await get<{ title: string }[]>(`/stock-api/suggest?q=${encodeURIComponent(query)}`);
                const link = (title: string, isNew: boolean) => () =>
                    replace([{ type: 'text', text: title, marks: [{ type: 'link', attrs: { href: isNew ? `${stockUrl(title)}?action=edit&redlink=1` : stockUrl(title), class: isNew ? 'new' : null } }] }]);
                for (const p of pages ?? []) out.push({ key: `p${p.title}`, label: p.title, detail: 'Stock のページ', insert: link(p.title, false) });
                if (kind === '[[' && query.trim() !== '' && !(pages ?? []).some((p) => p.title === query.trim())) {
                    out.push({ key: 'new', label: query.trim(), detail: '新しいページ', insert: link(query.trim(), true) });
                }
            }
            if (!controller.signal.aborted) {
                setItems(out);
                setActive(0);
            }
        }, 120);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [trigger, editor, groupTags]);

    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            const s = state.current;
            if (!s.open || event.isComposing) return;
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                event.stopPropagation();
                setActive((s.active + (event.key === 'ArrowDown' ? 1 : s.items.length - 1)) % s.items.length);
            } else if (event.key === 'Enter' || event.key === 'Tab') {
                event.preventDefault();
                event.stopPropagation();
                s.items[s.active]?.insert();
            } else if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                setTrigger(null);
            }
        };
        const dom = editor.view.dom;
        dom.addEventListener('keydown', onKey, true);
        return () => dom.removeEventListener('keydown', onKey, true);
    }, [editor]);

    if (!trigger || items.length === 0 || !pos) return null;

    return (
        <ul className="stock-picker" role="listbox" style={{ '--stock-picker-x': `${pos.left}px`, '--stock-picker-y': `${pos.top}px` } as CSSProperties}>
            {items.map((c, i) => (
                <li key={c.key} role="option" aria-selected={i === active} className={i === active ? 'is-active' : ''} onMouseDown={(e) => (e.preventDefault(), c.insert())}>
                    <span>{c.label}</span>
                    <small>{c.detail}</small>
                </li>
            ))}
        </ul>
    );
}

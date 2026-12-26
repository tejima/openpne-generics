import { router } from '@inertiajs/react';
import type { DragEvent } from 'react';
import { useState } from 'react';
import { ChevronDown, ChevronUp, GripVertical, Hash, Plus, Trash2 } from 'lucide-react';
import {
    addCategory,
    type FlowSection,
    MAX_CATEGORY_NAME,
    moveCategory,
    moveChannel,
    removeCategory,
    renameCategory,
    stepCategory,
    stepChannel,
    toLayoutPayload,
    withUncategorized,
} from '@/lib/priv8-flow-layout';

/**
 * priv8: 管理者が /flow のチャンネルをカテゴリーに分けて並べる（App\Features\Priv8Flow\FlowLayout）。
 * Discord と同じく全員共通。ドラッグのほか、↑↓ のボタン（キーボード・スマホ）でも動かせる。
 * 並べるのはサイトのすべてのグループで、メンバーにはそのうち自分の入っているものだけが見える。
 */
type Dragging = { kind: 'channel'; id: number } | { kind: 'category'; id: number } | null;

export function ArrangeChannels({ initial, onDone }: { initial: FlowSection[]; onDone: () => void }) {
    const [sections, setSections] = useState(() => withUncategorized(initial));
    const [dragging, setDragging] = useState<Dragging>(null);
    const [newName, setNewName] = useState('');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const save = () => {
        setSaving(true);
        setError(null);
        router.post('/flow/layout', { ...toLayoutPayload(sections) }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => onDone(),
            onError: (errors) => setError(Object.entries(errors).find(([key]) => key.endsWith('.name'))?.[1] ?? '保存できませんでした。もう一度お試しください'),
            onFinish: () => setSaving(false),
        });
    };

    // 落とした場所: チャンネルの上ならその前へ、区画の空きなら最後へ。カテゴリーはカテゴリーの前へ
    const dropOnChannel = (sectionId: number | null, index: number) => {
        if (dragging?.kind === 'channel') setSections((now) => moveChannel(now, dragging.id, sectionId, index));
        setDragging(null);
    };
    const dropOnCategory = (categoryIndex: number, sectionId: number | null, length: number) => {
        if (dragging?.kind === 'category') setSections((now) => moveCategory(now, dragging.id, categoryIndex));
        if (dragging?.kind === 'channel') setSections((now) => moveChannel(now, dragging.id, sectionId, length));
        setDragging(null);
    };
    const allow = (e: DragEvent) => {
        if (dragging) e.preventDefault();
    };

    const iconButton = 'rounded p-0.5 text-dc-muted hover:bg-dc-hover hover:text-dc-bright disabled:opacity-30';

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            <div className="flex-1 overflow-y-auto px-2 py-3">
                <p className="px-2 pb-2 text-xs text-dc-muted">ドラッグか ↑↓ で並べ替えます。並びは全員に共通です。</p>
                {sections.map((section, si) => {
                    const categoryIndex = si - 1;
                    return (
                        <div key={section.id ?? 'outside'} className="mb-3" onDragOver={allow} onDrop={(e) => {
                            e.preventDefault();
                            dropOnCategory(Math.max(0, categoryIndex + 1), section.id, section.groups.length);
                        }}>
                            {section.id === null ? (
                                <p className="px-2 pb-1 text-xs font-semibold tracking-wide text-dc-muted">カテゴリーの外（いちばん上に出る）</p>
                            ) : (
                                <div
                                    draggable
                                    onDragStart={(e) => {
                                        e.dataTransfer.setData('text/plain', `category:${section.id}`);
                                        e.dataTransfer.effectAllowed = 'move';
                                        setDragging({ kind: 'category', id: section.id! });
                                    }}
                                    onDragEnd={() => setDragging(null)}
                                    onDragOver={allow}
                                    onDrop={(e) => {
                                        e.preventDefault();
                                        e.stopPropagation();
                                        dropOnCategory(categoryIndex, section.id, 0);
                                    }}
                                    className={`flex items-center gap-1 rounded px-1 py-1 ${dragging?.kind === 'category' && dragging.id === section.id ? 'opacity-40' : ''}`}
                                >
                                    <GripVertical className="size-4 shrink-0 cursor-grab text-dc-faint" aria-hidden />
                                    <input
                                        aria-label="カテゴリーの名前"
                                        value={section.name}
                                        maxLength={MAX_CATEGORY_NAME}
                                        onChange={(e) => setSections((now) => now.map((s) => (s.id === section.id ? { ...s, name: e.target.value } : s)))}
                                        onBlur={(e) => setSections((now) => renameCategory(now, section.id!, e.target.value))}
                                        className="min-w-0 flex-1 rounded bg-dc-rail px-1.5 py-0.5 text-xs font-semibold tracking-wide text-dc-soft outline-none focus:ring-1 focus:ring-dc-blurple"
                                    />
                                    <button type="button" className={iconButton} disabled={si === 1} onClick={() => setSections((now) => stepCategory(now, section.id!, -1))} aria-label={`カテゴリー「${section.name}」を上へ`}>
                                        <ChevronUp className="size-4" aria-hidden />
                                    </button>
                                    <button type="button" className={iconButton} disabled={si === sections.length - 1} onClick={() => setSections((now) => stepCategory(now, section.id!, 1))} aria-label={`カテゴリー「${section.name}」を下へ`}>
                                        <ChevronDown className="size-4" aria-hidden />
                                    </button>
                                    <button type="button" className={`${iconButton} hover:text-dc-red`} onClick={() => setSections((now) => removeCategory(now, section.id!))} aria-label={`カテゴリー「${section.name}」を消す（中のチャンネルはカテゴリーの外へ）`} title="消す（中のチャンネルはカテゴリーの外へ）">
                                        <Trash2 className="size-4" aria-hidden />
                                    </button>
                                </div>
                            )}
                            <ul className="min-h-7 rounded">
                                {section.groups.map((g, gi) => {
                                    const first = si === 0 && gi === 0;
                                    const last = si === sections.length - 1 && gi === section.groups.length - 1;
                                    return (
                                        <li
                                            key={g.id}
                                            draggable
                                            onDragStart={(e) => {
                                                e.dataTransfer.setData('text/plain', `channel:${g.id}`);
                                                e.dataTransfer.effectAllowed = 'move';
                                                setDragging({ kind: 'channel', id: g.id });
                                            }}
                                            onDragEnd={() => setDragging(null)}
                                            onDragOver={allow}
                                            onDrop={(e) => {
                                                e.preventDefault();
                                                e.stopPropagation();
                                                dropOnChannel(section.id, gi);
                                            }}
                                            className={`group/ch flex items-center gap-1 rounded px-1 py-1 text-dc-muted hover:bg-dc-hover hover:text-dc-text ${dragging?.kind === 'channel' && dragging.id === g.id ? 'opacity-40' : ''}`}
                                        >
                                            <GripVertical className="size-4 shrink-0 cursor-grab text-dc-faint" aria-hidden />
                                            {g.picture ? (
                                                <img src={g.picture} alt="" className="size-4 shrink-0 rounded-sm object-cover" />
                                            ) : g.emoji ? (
                                                <span className="inline-flex size-4 shrink-0 items-center justify-center leading-none" aria-hidden>
                                                    {g.emoji}
                                                </span>
                                            ) : (
                                                <Hash className="size-4 shrink-0 text-dc-icon" aria-hidden />
                                            )}
                                            <span className="min-w-0 flex-1 truncate text-sm">{g.name}</span>
                                            <button type="button" className={iconButton} disabled={first} onClick={() => setSections((now) => stepChannel(now, g.id, -1))} aria-label={`${g.name} を上へ`}>
                                                <ChevronUp className="size-4" aria-hidden />
                                            </button>
                                            <button type="button" className={iconButton} disabled={last} onClick={() => setSections((now) => stepChannel(now, g.id, 1))} aria-label={`${g.name} を下へ`}>
                                                <ChevronDown className="size-4" aria-hidden />
                                            </button>
                                        </li>
                                    );
                                })}
                                {section.groups.length === 0 && <li className="px-2 py-1 text-xs text-dc-faint">ここへドラッグ</li>}
                            </ul>
                        </div>
                    );
                })}
                <form
                    className="flex items-center gap-1 px-1"
                    onSubmit={(e) => {
                        e.preventDefault();
                        setSections((now) => addCategory(now, newName));
                        setNewName('');
                    }}
                >
                    <input
                        aria-label="新しいカテゴリーの名前"
                        placeholder="新しいカテゴリー"
                        value={newName}
                        maxLength={MAX_CATEGORY_NAME}
                        onChange={(e) => setNewName(e.target.value)}
                        className="min-w-0 flex-1 rounded bg-dc-rail px-2 py-1 text-sm text-dc-text outline-none placeholder:text-dc-faint focus:ring-1 focus:ring-dc-blurple"
                    />
                    <button type="submit" className="flex items-center gap-0.5 rounded bg-dc-hover px-2 py-1 text-sm text-dc-soft hover:text-dc-bright">
                        <Plus className="size-4" aria-hidden />
                        追加
                    </button>
                </form>
            </div>
            <div className="border-t border-dc-edge p-2">
                {error && <p className="pb-1 text-sm text-dc-red">{error}</p>}
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onDone} className="rounded px-3 py-1.5 text-sm text-dc-soft hover:underline">
                        やめる
                    </button>
                    <button type="button" onClick={save} disabled={saving} className="rounded bg-dc-blurple px-3 py-1.5 text-sm font-medium text-dc-bright disabled:opacity-50">
                        保存
                    </button>
                </div>
            </div>
        </div>
    );
}

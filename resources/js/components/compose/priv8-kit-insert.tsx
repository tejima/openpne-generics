import { usePage } from '@inertiajs/react';
import type { Editor, JSONContent } from '@tiptap/core';
import { ArrowLeft, Blocks, ExternalLink, Plus, X } from 'lucide-react';
import { createContext, type FormEvent, type ReactNode, useContext, useEffect, useId, useMemo, useRef, useState } from 'react';
import { BodyLink, OwnLinksOpen } from '@/components/body-link';
import { KIT_KINDS, KitTile } from '@/components/priv8-kit-card';
import { Button, buttonVariants } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { Tip } from '@/components/ui/tooltip';
import { loadKitThings, type KitCard } from '@/lib/priv8-kit';
import { createKitThing, insertKitUrl, kitInsertUrl, type KitCreateKind, loadKitCreateOptions, searchKitThings } from '@/lib/priv8-kit-insert';
import type { PageProps } from '@/types';

/**
 * priv8: 入力欄に付ける「貼る」（kit-insert）。アンケート・マップ・Stock・チケットの物を選ぶか、その場で
 * 作ると、本文にそのリンクが入る（本文ではカードになる）。設定 PRIV8_KIT_FUSION がオフなら何も出さない。
 */

export interface KitInsertGroup {
    id: number;
    name: string;
}

/** 書き込む先のグループ（トピック・イベント）。そのグループの物を先に並べ、作る物もそのグループの物にする */
export const KitInsertGroupContext = createContext<KitInsertGroup | null>(null);

const NAME = 'アンケートやマップを貼る';

interface PickerProps {
    group: KitInsertGroup | null;
    /** 選んだ・作った物の URL。このあとウィンドウが閉じる */
    onInsert: (url: string) => void;
    /** ウィンドウが閉じたあと。入力欄にカーソルを戻す */
    onClosed: () => void;
    /** 本文に貼るのでないときの、ウィンドウの名前（flow-event-things） */
    name?: string;
    /** 一覧を出さず、書きかけの入った Stock のページから始める */
    draft?: KitDraft;
}

export interface KitDraft {
    title: string;
    content: string;
}

function usePageProps(): PageProps | null {
    try {
        return usePage<PageProps>().props;
    } catch {
        return null;
    }
}

/** ボタンと、選ぶ・作るウィンドウ。children はボタンの中身 */
export function KitInsertButton({ group, onInsert, onClosed, name = NAME, draft, className, disabled, children }: PickerProps & { className?: string; disabled?: boolean; children?: ReactNode }) {
    const page = usePageProps();
    const me = page?.priv8KitFusion === true ? (page.auth.user?.id ?? null) : null;
    const [open, setOpen] = useState(false);
    // 作っている間に閉じると、作った物が貼られないまま残る
    const [busy, setBusy] = useState(false);
    if (me === null) {
        return null;
    }

    return (
        <Dialog open={open} onOpenChange={(next) => !busy && setOpen(next)}>
            <Tip label={name}>
                <button
                    type="button"
                    aria-haspopup="dialog"
                    disabled={disabled}
                    // 押しても入力欄のカーソルを動かさない
                    onMouseDown={(event) => event.preventDefault()}
                    onClick={() => setOpen(true)}
                    className={
                        className ??
                        'inline-flex h-9 shrink-0 items-center gap-1 rounded-field px-2 text-sm text-muted-foreground transition-colors hover:bg-accent hover:text-accent-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-40 pointer-coarse:h-11'
                    }
                >
                    {children ?? (
                        <>
                            <Blocks className="size-4" aria-hidden />
                            貼る
                        </>
                    )}
                </button>
            </Tip>
            <DialogContent
                closeLabel="閉じる"
                className="top-4 flex max-h-[calc(100dvh-2rem)] flex-col sm:max-h-[80dvh]"
                // 探す欄に入れると、スマホではキーボードが一覧を隠す
                onOpenAutoFocus={(event) => {
                    event.preventDefault();
                    (event.currentTarget as HTMLElement).focus();
                }}
                onCloseAutoFocus={(event) => {
                    event.preventDefault();
                    onClosed();
                }}
            >
                <Picker
                    me={me}
                    group={group}
                    busy={busy}
                    setBusy={setBusy}
                    name={name}
                    draft={draft}
                    onDone={(card) => {
                        onInsert(kitInsertUrl(card.href, window.location.origin));
                        setBusy(false);
                        setOpen(false);
                    }}
                />
            </DialogContent>
        </Dialog>
    );
}

interface PickerBodyProps {
    me: number;
    group: KitInsertGroup | null;
    busy: boolean;
    setBusy: (busy: boolean) => void;
    name: string;
    draft?: KitDraft;
    onDone: (card: KitCard) => void;
}

function Picker({ me, group, busy, setBusy, name, draft, onDone }: PickerBodyProps) {
    const [creating, setCreating] = useState<KitCreateKind | null>(draft ? 'stock' : null);
    const [query, setQuery] = useState('');
    const groupId = group?.id ?? null;
    const [options, setOptions] = useState<{ kinds: KitCreateKind[]; tickets: boolean }>({ kinds: [], tickets: false });
    // undefined は取り寄せ中、null は取り寄せられなかった
    const [ofGroup, setOfGroup] = useState<KitCard[] | null | undefined>(undefined);
    const [mine, setMine] = useState<KitCard[] | null | undefined>(undefined);

    useEffect(() => {
        const controller = new AbortController();
        const { signal } = controller;
        const load = () => {
            void loadKitThings({ member: me }, signal).then((things) => !signal.aborted && setMine(things));
            if (groupId !== null) {
                void loadKitThings({ group: groupId }, signal).then((things) => !signal.aborted && setOfGroup(things));
            }
        };
        void loadKitCreateOptions(groupId, signal).then((next) => !signal.aborted && setOptions(next));
        load();
        // 別のタブで作って戻ってきたら、並べ直す
        window.addEventListener('focus', load);

        return () => {
            controller.abort();
            window.removeEventListener('focus', load);
        };
    }, [me, groupId]);

    const q = query.trim();
    const [found, setFound] = useState<{ q: string; things: KitCard[] | null } | null>(null);
    useEffect(() => {
        if (q === '') {
            return;
        }
        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            void searchKitThings(q, controller.signal).then((things) => !controller.signal.aborted && setFound({ q, things }));
        }, 200);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [q]);

    if (creating !== null) {
        return <CreateForm kind={creating} submitLabel={name === NAME ? '作って貼る' : '作って足す'} draft={creating === 'stock' ? draft : undefined} group={group} busy={busy} setBusy={setBusy} onBack={() => setCreating(null)} onDone={onDone} />;
    }

    const inGroup = new Set((ofGroup ?? []).map((card) => card.href));
    const others = mine?.filter((card) => !inGroup.has(card.href));

    return (
        <>
            <DialogTitle asChild>
                <Heading as="h2" variant="section">
                    {name}
                </Heading>
            </DialogTitle>
            <DialogDescription className="sr-only">{name === NAME ? '選ぶか作ると、本文にカードが入ります' : '選ぶか作ると、足されます'}</DialogDescription>
            {(options.kinds.length > 0 || options.tickets) && (
                <div className="mt-3 flex flex-wrap items-center gap-2" role="group" aria-label="新しく作る">
                    {options.kinds.map((kind) => (
                        <Button key={kind} type="button" variant="outline" size="sm" onClick={() => setCreating(kind)}>
                            <Plus className="size-4" aria-hidden />
                            {KIT_KINDS[kind].name}を作る
                        </Button>
                    ))}
                    {options.tickets && (
                        // 書きかけを残すため、別のタブで開く
                        <OwnLinksOpen.Provider value="new-tab">
                            <BodyLink href={`${window.location.origin}/tickets`} className={buttonVariants({ variant: 'outline', size: 'sm' })}>
                                <ExternalLink className="size-4" aria-hidden />
                                チケットを作る画面へ
                            </BodyLink>
                        </OwnLinksOpen.Provider>
                    )}
                </div>
            )}
            <Input type="search" className="mt-3 shrink-0" aria-label="題で探す" placeholder="題で探す" value={query} onChange={(event) => setQuery(event.target.value)} />
            <div className="-mx-2 mt-2 min-h-40 flex-1 overflow-y-auto overscroll-contain" aria-live="polite">
                {q !== '' ? (
                    <Things things={found?.q === q ? found.things : undefined} empty="見つかりませんでした" group={group} onPick={onDone} />
                ) : (
                    <>
                        {group !== null && ofGroup?.length !== 0 && <Things title={`${group.name} のもの`} things={ofGroup} empty="" group={group} onPick={onDone} />}
                        <Things title="自分が作ったもの・書いたもの" things={others} empty="まだありません。上で作るか、題で探せます" group={group} onPick={onDone} />
                    </>
                )}
            </div>
        </>
    );
}

function Things({ title, things, empty, group, onPick }: { title?: string; things: KitCard[] | null | undefined; empty: string; group: KitInsertGroup | null; onPick: (card: KitCard) => void }) {
    return (
        <section className="pb-2">
            {title && <h3 className="px-2 py-1 text-xs text-muted-foreground">{title}</h3>}
            {things === undefined && <p className="px-2 py-2 text-sm text-muted-foreground">読み込み中…</p>}
            {things === null && <p className="px-2 py-2 text-sm text-muted-foreground">読み込めませんでした。閉じて、もう一度開いてください。</p>}
            {things?.length === 0 && <p className="px-2 py-2 text-sm text-muted-foreground">{empty}</p>}
            <ul>
                {things?.map((card) => (
                    <li key={card.href}>
                        <button
                            type="button"
                            onClick={() => onPick(card)}
                            className="flex min-h-11 w-full items-center gap-3 rounded-lg px-2 py-2 text-left hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        >
                            <KitTile kind={card.kind} imageUrl={card.imageUrl} />
                            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                                <span className="truncate text-sm text-foreground">{card.title}</span>
                                <span className="truncate text-xs text-muted-foreground">{[KIT_KINDS[card.kind].name, card.line].filter(Boolean).join(' ・ ')}</span>
                                {/* 書き込む先とちがうグループの物は、読む人に見えないことがある */}
                                {card.group !== null && card.group.id !== group?.id && <span className="truncate text-xs text-foreground">{card.group.name} のメンバーだけが見られます</span>}
                            </span>
                        </button>
                    </li>
                ))}
            </ul>
        </section>
    );
}

const TITLE_LABEL: Record<KitCreateKind, string> = { form: '聞きたいこと', map: 'マップの名前', stock: 'ページの名前' };

function CreateForm({
    kind,
    submitLabel,
    draft,
    group,
    busy,
    setBusy,
    onBack,
    onDone,
}: {
    kind: KitCreateKind;
    /** 作るボタンの文字 */
    submitLabel: string;
    draft?: KitDraft;
    group: KitInsertGroup | null;
    busy: boolean;
    setBusy: (busy: boolean) => void;
    onBack: () => void;
    onDone: (card: KitCard) => void;
}) {
    const id = useId();
    const [title, setTitle] = useState(draft?.title ?? '');
    const [options, setOptions] = useState(['', '']);
    const [multiple, setMultiple] = useState(false);
    const [content, setContent] = useState(draft?.content ?? '');
    const [error, setError] = useState<string | null>(null);

    const filled = options.filter((option) => option.trim() !== '').length;
    const ready = title.trim() !== '' && (kind !== 'form' || filled >= 2) && (kind !== 'stock' || content.trim() !== '');

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        // React の出来事はウィンドウの外の書き込みのフォームまで上がり、書きかけが送られてしまう
        event.stopPropagation();
        if (busy || !ready) {
            return;
        }
        setBusy(true);
        setError(null);
        const result = await createKitThing({ kind, title: title.trim(), ...(kind === 'form' ? { options, multiple } : {}), ...(kind === 'stock' ? { content } : {}) }, group?.id ?? null);
        if ('card' in result) {
            onDone(result.card);

            return;
        }
        setError(result.error);
        setBusy(false);
    };

    const audience = group === null ? 'SNS のメンバー全員' : `${group.name} のメンバー`;

    return (
        <form onSubmit={submit} className="flex min-h-0 flex-col">
            <div className="flex items-center gap-1 pr-8">
                <button type="button" onClick={onBack} disabled={busy} aria-label="戻る" className="-ml-2 inline-flex size-9 items-center justify-center rounded-full text-muted-foreground hover:bg-accent">
                    <ArrowLeft className="size-5" aria-hidden />
                </button>
                <DialogTitle asChild>
                    <Heading as="h2" variant="section">
                        {KIT_KINDS[kind].name}を作る
                    </Heading>
                </DialogTitle>
            </div>
            <DialogDescription asChild>
                <p className="mt-1 text-sm text-muted-foreground">
                    {kind === 'form' && `${audience}が答えられます。結果は、答えた人にも見えます。`}
                    {kind === 'map' && `${audience}が見られて、書き込めます。場所は、作ったあとマップを開いて足します。`}
                    {kind === 'stock' && 'Stock は SNS のメンバー全員が読めて、直せます。'}
                </p>
            </DialogDescription>
            <div className="-mx-1 mt-3 min-h-0 flex-1 space-y-3 overflow-y-auto px-1 pb-1">
                <div className="space-y-1.5">
                    <label htmlFor={`${id}-title`} className="text-sm text-foreground">
                        {TITLE_LABEL[kind]}
                    </label>
                    <Input id={`${id}-title`} autoFocus required maxLength={200} value={title} onChange={(event) => setTitle(event.target.value)} />
                </div>
                {kind === 'form' && (
                    <fieldset className="space-y-2">
                        <legend className="mb-1.5 text-sm text-foreground">選択肢</legend>
                        {options.map((option, index) => (
                            <div key={index} className="flex items-center gap-1">
                                <Input
                                    aria-label={`選択肢 ${index + 1}`}
                                    maxLength={200}
                                    value={option}
                                    onChange={(event) => setOptions(options.map((old, i) => (i === index ? event.target.value : old)))}
                                />
                                {options.length > 2 && (
                                    <button
                                        type="button"
                                        aria-label={`選択肢 ${index + 1} を外す`}
                                        onClick={() => setOptions(options.filter((_, i) => i !== index))}
                                        className="inline-flex size-11 shrink-0 items-center justify-center rounded-full text-muted-foreground hover:bg-accent"
                                    >
                                        <X className="size-4" aria-hidden />
                                    </button>
                                )}
                            </div>
                        ))}
                        {options.length < 20 && (
                            <Button type="button" variant="ghost" size="sm" onClick={() => setOptions([...options, ''])}>
                                <Plus className="size-4" aria-hidden />
                                選択肢を足す
                            </Button>
                        )}
                        <label className="flex min-h-11 items-center gap-2 text-sm text-foreground">
                            <Checkbox checked={multiple} onChange={(event) => setMultiple(event.target.checked)} />
                            いくつでも選べるようにする
                        </label>
                    </fieldset>
                )}
                {kind === 'stock' && (
                    <div className="space-y-1.5">
                        <label htmlFor={`${id}-content`} className="text-sm text-foreground">
                            本文
                        </label>
                        <Textarea id={`${id}-content`} required rows={6} maxLength={20000} value={content} onChange={(event) => setContent(event.target.value)} />
                    </div>
                )}
                {error !== null && (
                    <p role="alert" className="text-sm text-destructive">
                        {error}
                    </p>
                )}
            </div>
            <Button type="submit" className="mt-3 self-start" loading={busy} disabled={!ready}>
                {submitLabel}
            </Button>
        </form>
    );
}

/**
 * テキストエリアに貼る。カーソルのあった所（まだ触っていない欄なら最後）に入れ、閉じたあと続きを打てるように戻す。
 * getField は、その欄の要素。
 */
export function useFieldInsert(getField: () => HTMLTextAreaElement | null, value: string, onChange: (value: string) => void): Pick<PickerProps, 'onInsert' | 'onClosed'> {
    const touched = useRef(false);
    const caret = useRef<number | null>(null);
    const field = useRef(getField);
    field.current = getField;

    useEffect(() => {
        const onFocus = (event: FocusEvent) => {
            if (event.target !== null && event.target === field.current()) {
                touched.current = true;
            }
        };
        document.addEventListener('focusin', onFocus);

        return () => document.removeEventListener('focusin', onFocus);
    }, []);

    return {
        onInsert: (url) => {
            const at = touched.current ? (field.current()?.selectionEnd ?? value.length) : value.length;
            const next = insertKitUrl(value, Math.min(at, value.length), url);
            caret.current = next.caret;
            onChange(next.value);
        },
        onClosed: () => {
            const element = field.current();
            element?.focus();
            if (caret.current !== null) {
                element?.setSelectionRange(caret.current, caret.current);
                caret.current = null;
            }
        },
    };
}

/** id のついたテキストエリア（日記・トピックの本文とコメント）に貼るボタン */
export function FieldKitInsert({ fieldId, value, onChange }: { fieldId: string; value: string; onChange: (value: string) => void }) {
    const group = useContext(KitInsertGroupContext);
    const insert = useFieldInsert(() => document.getElementById(fieldId) as HTMLTextAreaElement | null, value, onChange);

    return <KitInsertButton group={group} {...insert} />;
}

/** 書式つきの入力欄（RichTextEditor）に、URL のリンクとして貼るボタン */
export function RichKitInsert({ editor }: { editor: Editor }) {
    const group = useContext(KitInsertGroupContext);
    const insert = useMemo(() => (url: string) => insertRichKitUrl(editor, url), [editor]);

    return <KitInsertButton group={group} onInsert={insert} onClosed={() => editor.commands.focus()} />;
}

export function insertRichKitUrl(editor: Editor, url: string): void {
    const { $to } = editor.state.selection;
    const parent = $to.parent;
    const inParagraph = parent.type.name === 'paragraph';
    const link: JSONContent = parent.type.spec.code ? { type: 'text', text: url } : { type: 'text', text: url, marks: [{ type: 'link', attrs: { href: url } }] };
    // 段落の中では行を分ける。見出しなどでは改行が書式に残らないので、空白で離す
    const gap: JSONContent = inParagraph ? { type: 'hardBreak' } : { type: 'text', text: ' ' };
    const lead = $to.parentOffset > 0 && $to.nodeBefore?.type.name !== 'hardBreak' ? [gap] : [];
    const tail: JSONContent[] = $to.nodeAfter === null ? [{ type: 'text', text: ' ' }] : $to.nodeAfter.type.name === 'hardBreak' ? [] : [gap];

    editor
        .chain()
        .insertContentAt($to.pos, [...lead, link, ...tail])
        .run();
}

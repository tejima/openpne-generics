import { Link, router, usePage } from '@inertiajs/react';
import { ChevronRight, MessagesSquare, PenLine } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Avatar } from '@/components/avatar';
import { Timestamp } from '@/components/timestamp';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { loadDraft, saveDraft } from '@/lib/priv8-flow';
import { draftWithLink, loadKitPlaces, loadKitRefs, type KitPlaces, type KitRef } from '@/lib/priv8-kit';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

/**
 * priv8: ジェネリック機能の画面から SNS へ（2026-12-25、kit-to-sns。設定 PRIV8_KIT_FUSION、既定オフ）。
 * その物に触れている SNS の書き込みと、「SNS で話す」（Flow のチャンネルか日記を選ぶと、リンクの入った書きかけで開く）。
 * 書き込むのは本人で、ここからは何も投稿しない。
 */

/** 最初に出す数。残りは「もっと見る」 */
const FIRST = 5;

/** 設定がオンで、ログインしているか */
export function useKitTalk(): boolean {
    const { priv8KitFusion, auth } = usePage<PageProps>().props;

    return priv8KitFusion === true && Boolean(auth?.user);
}

/** その物に触れている会話と「SNS で話す」。設定がオフなら何も出さない */
export function KitTalk({ href, className }: { href: string; className?: string }) {
    return useKitTalk() ? <KitTalkSection key={href} href={href} className={className} /> : null;
}

function KitTalkSection({ href, className }: { href: string; className?: string }) {
    const [refs, setRefs] = useState<KitRef[] | null | undefined>(undefined);
    const [all, setAll] = useState(false);
    useEffect(() => {
        const abort = new AbortController();
        void loadKitRefs(href, abort.signal).then((found) => abort.signal.aborted || setRefs(found));

        return () => abort.abort();
    }, [href]);

    return (
        <section aria-label="SNS での会話" className={cn('text-foreground', className)}>
            <div className="flex items-center gap-2">
                <MessagesSquare className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                <Heading as="h2" variant="label" className="min-w-0 flex-1">
                    SNS での会話
                </Heading>
                <KitTalkButton href={href} />
            </div>
            <div className="mt-2">
                {refs === undefined ? (
                    <p className="text-xs text-muted-foreground">読み込み中…</p>
                ) : refs === null ? (
                    <p className="text-xs text-muted-foreground">会話を読み込めませんでした。</p>
                ) : refs.length === 0 ? (
                    <p className="text-xs text-muted-foreground">まだありません。Flow や日記にこのページのリンクを貼ると、ここに並びます。</p>
                ) : (
                    <>
                        <div className="divide-y divide-border">
                            {(all ? refs : refs.slice(0, FIRST)).map((r) => (
                                <RefRow key={`${r.kind}:${r.id}`} talk={r} />
                            ))}
                        </div>
                        {!all && refs.length > FIRST && (
                            <Button variant="ghost" size="sm" shape="pill" onClick={() => setAll(true)}>
                                もっと見る
                            </Button>
                        )}
                    </>
                )}
            </div>
        </section>
    );
}

function placeOf(talk: KitRef): string {
    const group = talk.group?.name ?? '';
    switch (talk.kind) {
        case 'talk':
            return `Flow #${group}`;
        case 'topic':
            return `${group} のトピック`;
        case 'event':
            return `${group} のイベント`;
        case 'timeline':
            return 'タイムライン';
        case 'diary':
            return '日記';
    }
}

function RefRow({ talk }: { talk: KitRef }) {
    const { author, title, excerpt, at } = talk;

    return (
        <Link href={talk.href} className="flex items-start gap-3 px-1 py-2.5 text-foreground no-underline hover:bg-accent">
            {author ? (
                <Avatar id={author.id} name={author.name} src={author.imageUrl} color={author.avatarColor} isAi={author.isAi} size="sm" decorative />
            ) : (
                <span className="size-8 shrink-0 rounded-full bg-muted" aria-hidden />
            )}
            <span className="min-w-0 flex-1">
                <span className="block truncate text-xs text-muted-foreground">
                    {author?.name ?? '退会したメンバー'} ・ {placeOf(talk)}
                    {at && (
                        <>
                            {' ・ '}
                            <Timestamp at={at} preset="listStamp" />
                        </>
                    )}
                </span>
                {title && <span className="block truncate text-sm">{title}</span>}
                {(excerpt || !title) && (
                    <span className={cn('line-clamp-2 break-words text-sm', (title || !excerpt) && 'text-muted-foreground')}>{excerpt ?? 'リンクを貼りました'}</span>
                )}
            </span>
        </Link>
    );
}

/** href は物そのもの（/map/1）。share は貼るリンクで、マップの中の場所のように物より細かいとき（/map/1?f=12） */
export function KitTalkButton({ href, share = href }: { href: string; share?: string }) {
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm" shape="pill" className="shrink-0">
                    <PenLine className="size-3.5" aria-hidden />
                    SNS で話す
                </Button>
            </DialogTrigger>
            <DialogContent closeLabel="閉じる" aria-describedby={undefined} className="flex max-h-[70dvh] flex-col">
                <DialogTitle asChild>
                    <Heading as="h2" variant="section">
                        どこで話しますか
                    </Heading>
                </DialogTitle>
                <Places href={href} link={`${window.location.origin}${share}`} />
            </DialogContent>
        </Dialog>
    );
}

const ROW = 'flex w-full items-center gap-3 rounded-lg px-2 py-2.5 text-left text-sm hover:bg-accent';

function Places({ href, link }: { href: string; link: string }) {
    const [places, setPlaces] = useState<KitPlaces | null | undefined>(undefined);
    useEffect(() => {
        const abort = new AbortController();
        void loadKitPlaces(href, abort.signal).then((found) => abort.signal.aborted || setPlaces(found));

        return () => abort.abort();
    }, [href]);

    if (places === undefined) {
        return <p className="py-4 text-sm text-muted-foreground">読み込み中…</p>;
    }
    if (places === null) {
        return <p className="py-4 text-sm text-muted-foreground">読み込めませんでした。開き直してください。</p>;
    }

    return (
        <>
            <p className="mt-1 text-xs text-muted-foreground">
                {places.groupOnly === null
                    ? '選ぶと、リンクの入った書きかけで開きます。送るまで投稿されません。'
                    : `「${places.groupOnly}」のメンバーだけが開けるページです。選ぶと、リンクの入った書きかけで開きます。`}
            </p>
            <div className="-mx-2 mt-2 min-h-0 overflow-y-auto">
                {places.channels.map((channel) => (
                    <button key={channel.id} type="button" className={ROW} onClick={() => talkIn(channel.id, link)}>
                        <span className="flex size-8 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-muted" aria-hidden>
                            {channel.imageUrl ? <img src={channel.imageUrl} alt="" className="size-full object-cover" /> : (channel.emoji ?? '#')}
                        </span>
                        <span className="min-w-0 flex-1 truncate">{channel.name}</span>
                        <span className="shrink-0 text-xs text-muted-foreground">Flow</span>
                        <ChevronRight className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                    </button>
                ))}
                {places.diary && (
                    <button type="button" className={ROW} onClick={() => router.visit(`/diary/new?${new URLSearchParams({ body: `${link}\n\n` }).toString()}`)}>
                        <span className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-muted" aria-hidden>
                            <PenLine className="size-4" />
                        </span>
                        <span className="min-w-0 flex-1 truncate">日記に書く</span>
                        <ChevronRight className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                    </button>
                )}
                {places.channels.length === 0 && !places.diary && <p className="px-2 py-2 text-sm text-muted-foreground">書ける場所がありません。</p>}
            </div>
        </>
    );
}

/** Flow の入力欄は、この端末に覚えた書きかけから始まる（lib/priv8-flow の saveDraft）。そこへリンクを足してから開く */
function talkIn(groupId: number, link: string) {
    let store: Storage | null = null;
    try {
        store = window.localStorage;
    } catch {
        // 覚えられない端末では、チャンネルを開くだけ
    }
    const draft = loadDraft(store, groupId);
    saveDraft(store, groupId, { body: draftWithLink(draft?.body ?? '', link), mentions: draft?.mentions ?? [] });
    router.visit(`/flow/${groupId}`);
}

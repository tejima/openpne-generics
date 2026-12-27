import { usePage } from '@inertiajs/react';
import { BookOpen, ClipboardCheck, ClipboardList, LayoutGrid, Lock, type LucideIcon, MapPinned, Ticket } from 'lucide-react';
import { type ReactNode, type RefObject, useEffect, useLayoutEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import { BodyLink } from '@/components/body-link';
import type { KitCard, KitKind } from '@/lib/priv8-kit';
import { cachedKitCard, type KitAnswer, type KitLink, kitLinkOf, loadKitCard, showsOwnUrl } from '@/lib/priv8-kit-links';
import { cn } from '@/lib/utils';
import { SITE_APPS } from '@/site/apps';
import type { PageProps } from '@/types';

/**
 * priv8: ジェネリック機能（アンケート・マップ・Stock・チケット）の共通のカードと、本文に貼ったリンクを
 * そのカードに替える所（kit-fusion）。設定 PRIV8_KIT_FUSION がオフなら何もせず、今までのカードのまま。
 */

const KINDS: Partial<Record<KitKind, { name: string; icon: LucideIcon }>> = {
    form: { name: 'アンケート', icon: ClipboardList },
    map: { name: 'マップ', icon: MapPinned },
    stock: { name: 'Stock', icon: BookOpen },
    ticket: { name: 'チケット', icon: Ticket },
    circular: { name: '回覧', icon: ClipboardCheck },
    ...Object.fromEntries(SITE_APPS.map(({ kind, name, icon }) => [kind, { name, icon }])),
};

/** 種類の名前とアイコン。サイトのアプリの登録（resources/js/site/apps.ts）が抜けていても、画面は止めない */
export function kitKind(kind: KitKind): { name: string; icon: LucideIcon } {
    return KINDS[kind] ?? { name: 'アプリ', icon: LayoutGrid };
}

// `!` は、.rich-body a（本文のリンクの色と下線）より強くするため。inline-flex なのは、すぐ後ろの改行で空の行を作らないため
const FRAME =
    'my-1 inline-flex w-full max-w-sm items-center gap-3 rounded-xl border border-border bg-card px-3 py-2.5 align-top break-normal! whitespace-normal text-foreground! no-underline! hover:bg-accent';

/** カード 1 枚。href は、本文に貼られた形（#見出し 付きなど）のまま開かせるとき */
export function KitCardView({ card, href, className }: { card: KitCard; href?: string; className?: string }) {
    return (
        // BodyLink は絶対の URL だけをリンクにするので、サイト内の道（card.href）は origin を付けて渡す
        <BodyLink href={new URL(href ?? card.href, window.location.origin).href} className={cn(FRAME, className)}>
            <KitTile kind={card.kind} imageUrl={card.imageUrl} />
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="truncate text-sm">
                    {card.line && <span className="sr-only">{kitKind(card.kind).name}: </span>}
                    {card.title}
                </span>
                <span className="truncate text-xs text-muted-foreground">{card.line ?? kitKind(card.kind).name}</span>
            </span>
            {card.action && (
                <span className={card.action.primary ? 'shrink-0 rounded-full bg-foreground px-3 py-1 text-xs text-card' : 'shrink-0 text-xs text-muted-foreground'}>
                    {card.action.label}
                </span>
            )}
        </BodyLink>
    );
}

export function KitTile({ kind, imageUrl }: { kind: KitKind; imageUrl?: string | null }) {
    const Icon = kitKind(kind).icon;

    return imageUrl ? (
        <img src={imageUrl} alt="" loading="lazy" className="size-9 shrink-0 rounded-lg bg-muted object-cover" />
    ) : (
        <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-foreground/10 text-foreground">
            <Icon className="size-5" aria-hidden />
        </span>
    );
}

function useKitFusion(): boolean {
    try {
        return usePage<PageProps>().props.priv8KitFusion === true;
    } catch {
        return false;
    }
}

/** 本文の URL がジェネリック機能のリンクなら、その中身（設定がオフ・ほかのリンクは null） */
export function useKitLink(href: string): KitLink | null {
    const enabled = useKitFusion();

    return enabled && typeof window !== 'undefined' ? kitLinkOf(href, window.location.origin) : null;
}

/** 本文のリンク一つ。カード・取り寄せ中の同じ高さの枠・「見られない」・URL のまま（children）のどれか */
export function KitLinkCard({ href, link, children }: { href: string; link: KitLink; children: ReactNode }) {
    const { path, kind } = link;
    const [state, setState] = useState<{ path: string; answer: KitAnswer | undefined; done: boolean }>(() => ({ path, answer: cachedKitCard(path), done: false }));
    useEffect(() => {
        let live = true;
        void loadKitCard(path).then((answer) => live && setState({ path, answer, done: true }));

        return () => {
            live = false;
        };
    }, [path]);

    const current = state.path === path ? state : { answer: cachedKitCard(path), done: false };
    if (current.answer) {
        return <KitCardView card={current.answer} href={href} />;
    }
    if (current.answer === undefined && !current.done) {
        // カードと同じ高さにして、中身が届いたときに下の書き込みが動かないようにする
        return (
            <BodyLink href={href} className={FRAME}>
                <KitTile kind={kind} />
                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span className="truncate text-sm text-muted-foreground">読み込み中…</span>
                    <span className="truncate text-xs text-muted-foreground">{kitKind(kind).name}</span>
                </span>
            </BodyLink>
        );
    }
    // まだ無い Stock のページは開けば書けるので、リンクを残す
    if (current.answer === undefined || kind === 'stock') {
        return (
            <BodyLink href={href} className="break-all text-link underline">
                {children}
            </BodyLink>
        );
    }

    return (
        <span className="inline-flex items-center gap-1 text-muted-foreground">
            <Lock className="size-3.5" aria-hidden />
            見られない{kitKind(kind).name}
        </span>
    );
}

/**
 * サーバーが描いた本文（RichBody の HTML）の中で、URL をそのまま字にしたリンクをカードに替える。HTML は React が
 * 持たないので、リンクを隠して後ろに置き場を作り、そこへ描く。隠したリンクは、ほかの差し替え（
 * アンケートとマップの今までのカード）が飛ばすので、それらより先に呼ぶ。
 */
export function useKitLinkCards(root: RefObject<HTMLElement | null>, html: string | null): ReactNode {
    const enabled = useKitFusion();
    const [slots, setSlots] = useState<{ el: HTMLElement; href: string; link: KitLink; text: string }[]>([]);

    useLayoutEffect(() => {
        const element = root.current;
        if (!enabled || html === null || element === null) {
            return;
        }
        const made: { el: HTMLElement; href: string; link: KitLink; text: string; anchor: HTMLAnchorElement }[] = [];
        for (const anchor of element.querySelectorAll('a[href]')) {
            if (!(anchor instanceof HTMLAnchorElement)) {
                continue;
            }
            const link = kitLinkOf(anchor.href, window.location.origin);
            const text = (anchor.textContent ?? '').trim();
            if (link === null || !showsOwnUrl(text, anchor.href)) {
                continue;
            }
            const el = document.createElement('span');
            anchor.after(el);
            anchor.hidden = true;
            made.push({ el, href: anchor.href, link, text, anchor });
        }
        setSlots(made);

        return () => {
            for (const { el, anchor } of made) {
                el.remove();
                anchor.hidden = false;
            }
            setSlots([]);
        };
    }, [root, html, enabled]);

    return slots.map((slot, i) =>
        createPortal(
            <KitLinkCard href={slot.href} link={slot.link}>
                {slot.text}
            </KitLinkCard>,
            slot.el,
            `kit-link-${i}`,
        ),
    );
}

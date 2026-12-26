import { usePage } from "@inertiajs/react";
import { Check, Lock, MapPinned, MessageCircle, StickyNote } from "lucide-react";
import {
    type CSSProperties,
    type ReactNode,
    type RefObject,
    useEffect,
    useLayoutEffect,
    useState,
} from "react";
import { createPortal } from "react-dom";
import { BodyLink } from "@/components/body-link";
import { FaceMarker, MapWindowView } from "@/components/priv8-map-places";
import {
    cachedMapLink,
    loadMapLink,
    mapLinkKey,
    mapLinkOf,
    type MapLinkAnswer,
    type MapLinkCardData,
    type MapLinkRef,
} from "@/lib/priv8-map-links";
import type { PageProps } from "@/types";

/**
 * priv8: 本文に貼ったマップのリンクを、小さな地図の窓と名前のカードで見せる（map-sns-place-link）。
 * 見られないマップは「見られないマップ」とだけ。取り寄せる前・取り寄せられないときは URL のまま。
 * マップの機能が切られていれば何もしない。
 */

function useMapsEnabled(): boolean {
    try {
        return usePage<PageProps>().props.priv8Maps === true;
    } catch {
        return false;
    }
}

/** 本文の URL がマップのリンクなら、その中身（マップが切られている・ほかのリンクは null） */
export function useMapLinkRef(href: string): MapLinkRef | null {
    const enabled = useMapsEnabled();
    return enabled && typeof window !== "undefined"
        ? mapLinkOf(href, window.location.origin)
        : null;
}

function useMapLink(ref: MapLinkRef | null): MapLinkAnswer | null {
    const key = ref === null ? null : mapLinkKey(ref);
    const [answer, setAnswer] = useState<MapLinkAnswer | null>(() =>
        ref === null ? null : (cachedMapLink(ref) ?? null),
    );
    useEffect(() => {
        if (ref === null) {
            return;
        }
        let live = true;
        void loadMapLink(ref).then((a) => live && setAnswer(a));
        return () => {
            live = false;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps -- key は ref の中身
    }, [key]);

    return answer;
}

/** 本文のマップのリンク一つ。カード・「見られないマップ」・URL のまま（children）のどれか */
export function MapLinkCard({
    href,
    mapRef,
    children,
}: {
    href: string;
    mapRef: MapLinkRef;
    children: ReactNode;
}) {
    const answer = useMapLink(mapRef);
    if (answer === null) {
        return (
            <BodyLink href={href} className="break-all text-link underline">
                {children}
            </BodyLink>
        );
    }
    if ("hidden" in answer) {
        return (
            <span className="inline-flex items-center gap-1 text-muted-foreground">
                <Lock className="size-3.5" aria-hidden />
                見られないマップ
            </span>
        );
    }
    const card = answer.card;
    if (!card.window || card.missing) {
        // マップそのもの・見つからない場所は、名前だけのリンク
        return (
            <BodyLink href={href} className="text-link underline">
                <MapPinned
                    className="mr-0.5 inline size-4 align-[-3px]"
                    aria-hidden
                />
                {card.mapTitle}
                {card.missing ? "（この場所は見つかりません）" : ""}
            </BodyLink>
        );
    }

    return (
        <BodyLink
            href={href}
            className="my-1 flex w-full max-w-sm overflow-hidden rounded-xl border border-border bg-card align-top whitespace-normal text-foreground no-underline hover:bg-accent"
        >
            <MapWindowView
                window={card.window}
                marker={<Marker card={card} />}
                className="min-h-20 w-28 shrink-0 self-stretch"
            />
            <span className="flex min-w-0 flex-col justify-center gap-0.5 px-3 py-2">
                <span className="truncate text-sm">{card.name}</span>
                {card.kind === "note" && (
                    <span className="flex items-center gap-2 text-xs text-muted-foreground">
                        <span className="min-w-0 truncate">
                            {card.author ?? "退会したメンバー"}
                        </span>
                        {(card.replies ?? 0) > 0 && (
                            <span
                                className="flex shrink-0 items-center gap-0.5"
                                aria-label={`返信 ${card.replies} 件`}
                            >
                                <MessageCircle className="size-3" aria-hidden />
                                {card.replies}
                            </span>
                        )}
                        {card.resolved && (
                            <span className="flex shrink-0 items-center gap-0.5">
                                <Check className="size-3" aria-hidden />
                                解決済み
                            </span>
                        )}
                    </span>
                )}
                {card.note && (
                    <span className="truncate text-xs text-muted-foreground">
                        {card.note}
                    </span>
                )}
                <span className="flex items-center gap-1 truncate text-xs text-muted-foreground">
                    <MapPinned className="size-3.5 shrink-0" aria-hidden />
                    {card.mapTitle}
                </span>
                {card.window.tiles && (
                    <span className="truncate text-3xs text-muted-foreground">
                        {card.window.tiles.attribution}
                    </span>
                )}
            </span>
        </BodyLink>
    );
}

function Marker({ card }: { card: MapLinkCardData }) {
    if (card.kind === "feature") {
        const color = /^#[0-9a-fA-F]{3,8}$/.test(card.color ?? "")
            ? card.color
            : undefined;
        return (
            <span
                className="flex size-7 items-center justify-center rounded-full border-2 border-background bg-(--pin,var(--color-primary)) text-sm text-primary-foreground shadow-md"
                style={
                    color ? ({ "--pin": color } as CSSProperties) : undefined
                }
            >
                {card.icon || <MapPinned className="size-4" aria-hidden />}
            </span>
        );
    }
    if (card.kind === "note") {
        return (
            <span className="flex size-7 items-center justify-center rounded-md bg-priv8-note text-priv8-note-foreground shadow-md">
                <StickyNote className="size-4" aria-hidden />
            </span>
        );
    }
    if (card.imageUrl) {
        return <FaceMarker src={card.imageUrl} className="size-8" />;
    }
    return (
        <span className="flex size-8 items-center justify-center rounded-full border-2 border-background bg-primary text-sm text-primary-foreground shadow-md">
            {[...(card.name ?? "?")][0]}
        </span>
    );
}

/**
 * サーバーが描いた本文（RichBody の HTML）の中で、URL をそのまま字にしたマップのリンクをカードに替える。
 * HTML は React が持たないので、リンクの後ろに置き場を作ってそこへ描く（返す要素をどこかに置く）。
 */
export function useMapLinkCards(
    root: RefObject<HTMLElement | null>,
    html: string | null,
): ReactNode {
    const enabled = useMapsEnabled();
    const [slots, setSlots] = useState<
        { el: HTMLElement; href: string; ref: MapLinkRef; text: string }[]
    >([]);

    useLayoutEffect(() => {
        const element = root.current;
        if (!enabled || html === null || element === null) {
            return;
        }
        const made: {
            el: HTMLElement;
            href: string;
            ref: MapLinkRef;
            text: string;
            anchor: HTMLAnchorElement;
        }[] = [];
        for (const anchor of element.querySelectorAll("a[href]")) {
            // 隠れているのは、共通のカードに替えたリンク（useKitLinkCards）
            if (!(anchor instanceof HTMLAnchorElement) || anchor.hidden) {
                continue;
            }
            const ref = mapLinkOf(anchor.href, window.location.origin);
            const shown = (anchor.textContent ?? "").trim();
            if (
                ref === null ||
                (shown !== anchor.getAttribute("href") && shown !== anchor.href)
            ) {
                continue;
            }
            const el = document.createElement("span");
            el.className = "priv8-map-link-slot";
            anchor.after(el);
            anchor.hidden = true;
            made.push({ el, href: anchor.href, ref, text: shown, anchor });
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

    return slots.map((s, i) =>
        createPortal(
            <MapLinkCard href={s.href} mapRef={s.ref}>
                {s.text}
            </MapLinkCard>,
            s.el,
            `map-link-${i}`,
        ),
    );
}

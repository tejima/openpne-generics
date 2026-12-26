import { usePage } from "@inertiajs/react";
import { ClipboardList, Lock } from "lucide-react";
import {
    type ReactNode,
    type RefObject,
    useEffect,
    useLayoutEffect,
    useState,
} from "react";
import { createPortal } from "react-dom";
import { BodyLink } from "@/components/body-link";
import {
    cachedFormLink,
    formAction,
    formCount,
    formDeadline,
    formIdOf,
    loadFormLink,
    type FormCardData,
    type FormLinkAnswer,
} from "@/lib/priv8-form-links";
import type { PageProps } from "@/types";

/**
 * priv8: 本文に貼ったアンケートのリンク（/forms/{id}）を、題・締め切り・回答数・「答える／回答済み」のカードで見せる
 * （form-sns-card）。見られないアンケートは「見られないアンケート」とだけ。取り寄せる前・取り寄せられないときは URL のまま。
 * アンケートの機能が切られていれば何もしない。
 */

function useFormsEnabled(): boolean {
    try {
        return usePage<PageProps>().props.priv8Forms === true;
    } catch {
        return false;
    }
}

/** 本文の URL がアンケートのリンクなら、その id（切られている・ほかのリンクは null） */
export function useFormLinkId(href: string): number | null {
    const enabled = useFormsEnabled();
    return enabled && typeof window !== "undefined"
        ? formIdOf(href, window.location.origin)
        : null;
}

function useFormLink(id: number): FormLinkAnswer | null {
    const [answer, setAnswer] = useState<FormLinkAnswer | null>(
        () => cachedFormLink(id) ?? null,
    );
    useEffect(() => {
        let live = true;
        void loadFormLink(id).then((a) => live && setAnswer(a));
        return () => {
            live = false;
        };
    }, [id]);

    return answer;
}

/** 本文のアンケートのリンク一つ。カード・「見られないアンケート」・URL のまま（children）のどれか */
export function FormLinkCard({
    href,
    formId,
    children,
}: {
    href: string;
    formId: number;
    children: ReactNode;
}) {
    const answer = useFormLink(formId);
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
                見られないアンケート
            </span>
        );
    }

    return <FormCard card={answer.card} href={href} />;
}

/** アンケートのカード（本文のリンク・グループのページで使う） */
export function FormCard({
    card,
    href,
}: {
    card: FormCardData;
    href?: string;
}) {
    const deadline = formDeadline(card);
    const action = formAction(card);
    const open = card.canAnswer && !card.answered && !card.mine;

    return (
        <BodyLink
            href={href ?? `/forms/${card.id}`}
            className="my-1 flex w-full max-w-sm items-center gap-3 rounded-xl border border-border bg-card px-3 py-2.5 align-top whitespace-normal text-foreground no-underline hover:bg-accent"
        >
            <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                <ClipboardList className="size-5" aria-hidden />
            </span>
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="truncate text-sm">{card.title}</span>
                <span className="truncate text-xs text-muted-foreground">
                    {[deadline, formCount(card)]
                        .filter(Boolean)
                        .join(" ・ ")}
                </span>
            </span>
            <span
                className={
                    open
                        ? "shrink-0 rounded-full bg-primary px-3 py-1 text-xs text-primary-foreground"
                        : "shrink-0 text-xs text-muted-foreground"
                }
            >
                {action}
            </span>
        </BodyLink>
    );
}

/**
 * サーバーが描いた本文（RichBody の HTML）の中で、URL をそのまま字にしたアンケートのリンクをカードに替える。
 * HTML は React が持たないので、リンクの後ろに置き場を作ってそこへ描く（返す要素をどこかに置く）。
 */
export function useFormLinkCards(
    root: RefObject<HTMLElement | null>,
    html: string | null,
): ReactNode {
    const enabled = useFormsEnabled();
    const [slots, setSlots] = useState<
        { el: HTMLElement; href: string; id: number; text: string }[]
    >([]);

    useLayoutEffect(() => {
        const element = root.current;
        if (!enabled || html === null || element === null) {
            return;
        }
        const made: {
            el: HTMLElement;
            href: string;
            id: number;
            text: string;
            anchor: HTMLAnchorElement;
        }[] = [];
        for (const anchor of element.querySelectorAll("a[href]")) {
            // 隠れているのは、共通のカードに替えたリンク（useKitLinkCards）
            if (!(anchor instanceof HTMLAnchorElement) || anchor.hidden) {
                continue;
            }
            const id = formIdOf(anchor.href, window.location.origin);
            const shown = (anchor.textContent ?? "").trim();
            if (
                id === null ||
                (shown !== anchor.getAttribute("href") && shown !== anchor.href)
            ) {
                continue;
            }
            const el = document.createElement("span");
            el.className = "priv8-form-link-slot";
            anchor.after(el);
            anchor.hidden = true;
            made.push({ el, href: anchor.href, id, text: shown, anchor });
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
            <FormLinkCard href={s.href} formId={s.id}>
                {s.text}
            </FormLinkCard>,
            s.el,
            `form-link-${i}`,
        ),
    );
}

/**
 * priv8: 本文に貼ったアンケートのリンク（/forms/{id}）を見分けて、カードの中身を取り寄せる（form-sns-card）。
 * 答えは画面を移っても使い回す。見られないアンケートは hidden。
 */

/** 自分のサイトの /forms/{id} なら、その id（編集・結果の画面などほかのパスは null） */
export function formIdOf(href: string, origin: string): number | null {
    let url: URL;
    try {
        url = new URL(href, origin);
    } catch {
        return null;
    }
    if (url.origin !== origin || url.hash !== "" || url.search !== "") {
        return null;
    }
    const match = /^\/forms\/(\d+)\/?$/.exec(url.pathname);
    const id = match ? Number(match[1]) : NaN;

    return Number.isSafeInteger(id) && id > 0 ? id : null;
}

/** App\Features\Priv8Forms\FormLinkCard */
export interface FormCardData {
    id: number;
    title: string;
    status: "draft" | "open" | "closed";
    closesAt: string | null;
    responses: number;
    /** 先着の人数（決めていなければ null）と、達して受け付けを終えたか */
    limit: number | null;
    full: boolean;
    answered: boolean;
    canAnswer: boolean;
    mine: boolean;
}

export type FormLinkAnswer = { card: FormCardData } | { hidden: true };

const known = new Map<number, FormLinkAnswer>();
const pending = new Map<number, Promise<FormLinkAnswer | null>>();

export function cachedFormLink(id: number): FormLinkAnswer | undefined {
    return known.get(id);
}

/** カードの中身。取り寄せられなければ null（URL のまま見せ、次に描くときにまた尋ねる） */
export function loadFormLink(id: number): Promise<FormLinkAnswer | null> {
    const hit = known.get(id);
    if (hit !== undefined) {
        return Promise.resolve(hit);
    }
    const running = pending.get(id);
    if (running) {
        return running;
    }
    const promise = fetch(`/forms/${id}/card`, {
        headers: { Accept: "application/json" },
        credentials: "same-origin",
    })
        .then(async (res): Promise<FormLinkAnswer | null> => {
            if (res.status === 404 || res.status === 403) {
                return { hidden: true };
            }
            if (!res.ok) {
                return null;
            }
            const body = (await res.json()) as { card?: FormCardData };

            return body.card ? { card: body.card } : null;
        })
        .catch(() => null)
        .then((answer) => {
            pending.delete(id);
            if (answer !== null) {
                known.set(id, answer);
            }

            return answer;
        });
    pending.set(id, promise);

    return promise;
}

/** 締め切りの見せ方（「12/25 18:00 まで」「締め切りました」） */
export function formDeadline(
    card: FormCardData,
    now: Date = new Date(),
): string | null {
    if (card.status === "draft") {
        return "下書き";
    }
    if (card.full) {
        return "定員に達しました";
    }
    if (card.status === "closed") {
        return "締め切りました";
    }
    if (card.closesAt === null) {
        return null;
    }
    const at = new Date(card.closesAt);
    const pad = (n: number) => String(n).padStart(2, "0");
    const day =
        at.getFullYear() === now.getFullYear()
            ? `${at.getMonth() + 1}/${at.getDate()}`
            : `${at.getFullYear()}/${at.getMonth() + 1}/${at.getDate()}`;

    return `${day} ${pad(at.getHours())}:${pad(at.getMinutes())} まで`;
}

/** 集まりぐあい（「回答 3件」、先着のあいだは「先着 20人（あと 3人）」） */
export function formCount(card: FormCardData): string {
    return card.limit !== null && card.status === "open"
        ? `先着 ${card.limit}人（あと ${Math.max(0, card.limit - card.responses)}人）`
        : `回答 ${card.responses}件`;
}

/** カードの右の言葉（答える・回答済み・結果を見る） */
export function formAction(card: FormCardData): string {
    if (card.mine) {
        return "作ったアンケート";
    }
    if (card.answered) {
        return card.canAnswer ? "回答済み（直す）" : "回答済み";
    }

    return card.canAnswer ? "答える" : "見る";
}

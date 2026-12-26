import type { PageProps } from "@/types";
import { Head, Link, router, usePage } from "@inertiajs/react";
import { AlertTriangle, CreditCard, Settings } from "lucide-react";
import { useEffect, useMemo, useRef, useState } from "react";
import { KitTalk, useKitTalk } from "@/components/priv8-kit-talk";
import { TicketCard, TicketsShell } from "@/components/priv8-tickets-shell";
import { Button } from "@/components/ui/button";
import { Heading } from "@/components/ui/heading";
import type { PublicEvent, TypeRow } from "./types";
import { formatDate, SALE_LABEL, UNTITLED_EVENT, yen } from "./types";

type Props = PageProps & {
    event: PublicEvent;
    types: TypeRow[];
    heldCount: number;
    canBuy: boolean;
    isBuyer: boolean;
    isAudience: boolean;
    canManage: boolean;
    payjp: { publicKey: string | null; disabledReason: string | null };
    buyer: { name: string; email: string };
    /** 3D セキュアの本人認証を待っている自分の注文（購入のあと ?tds= で戻ってきたとき） */
    pendingTds: { orderId: number; chargeId: string; amount: number } | null;
    errors?: Record<string, string>;
};

/* payjp.js v2（https://pay.jp/docs/payjs）。カードの番号は Pay.jp の枠の中に入り、このサイトには来ない */
type PayjpCard = { mount: (el: HTMLElement) => void; unmount?: () => void };
type PayjpInstance = {
    elements: () => { create: (kind: "card", opts?: object) => PayjpCard };
    createToken: (card: PayjpCard) => Promise<{ id?: string; error?: { message: string } }>;
    /** 3D セキュアの本人認証のウィンドウ（支払いの id を渡す。閉じたら解決する） */
    openThreeDSecureDialog: (resourceId: string) => Promise<unknown>;
};
declare global {
    interface Window {
        Payjp?: (publicKey: string) => PayjpInstance;
    }
}

function loadPayjp(): Promise<void> {
    if (window.Payjp) return Promise.resolve();
    return new Promise((resolve, reject) => {
        const s = document.createElement("script");
        s.src = "https://js.pay.jp/v2/pay.js";
        s.onload = () => resolve();
        s.onerror = () => reject(new Error("payjp.js"));
        document.head.appendChild(s);
    });
}

/** priv8: イベントの画面と購入（/tickets/{id}）。 */
export default function TicketShow() {
    const { event, types, heldCount, canBuy, isBuyer, isAudience, canManage, payjp, buyer, pendingTds, errors = {} } = usePage<Props>().props;
    const talkOn = useKitTalk();
    const [qty, setQty] = useState<Record<number, number>>({});
    const [names, setNames] = useState<string[]>([]);
    const [name, setName] = useState(buyer.name);
    const [email, setEmail] = useState(buyer.email);
    const [agreed, setAgreed] = useState<number[]>([]);
    const [busy, setBusy] = useState(false);
    const [cardError, setCardError] = useState<string | null>(null);
    const cardEl = useRef<HTMLDivElement>(null);
    // 手元の確認用の偽の決済（サーバーの PAYJP_FAKE、APP_ENV=local のときだけ "fake" が来る）
    const fake = payjp.publicKey === "fake";
    const [fakeCard, setFakeCard] = useState("");
    // サーバーが返したカードのエラーは、カードを入れ直したら消す（次に送るまで）
    const [serverCardErrorHidden, setServerCardErrorHidden] = useState(false);
    const payjpRef = useRef<{ instance: PayjpInstance; card: PayjpCard } | null>(null);

    const total = useMemo(() => types.reduce((sum, t) => sum + t.price * (qty[t.id] ?? 0), 0), [types, qty]);
    const count = Object.values(qty).reduce((a, b) => a + b, 0);
    const admissionCount = types.reduce((n, t) => n + (t.admission ? (qty[t.id] ?? 0) : 0), 0);
    const left = Math.max(0, event.maxPerMember - heldCount);
    const needsCard = total > 0;
    const payBlocked = needsCard && payjp.publicKey === null;
    const allAgreed = event.agreements.every((_, i) => agreed.includes(i));

    useEffect(() => {
        if (!canBuy || payjp.publicKey === null || fake || !cardEl.current || payjpRef.current) return;
        let cancelled = false;
        loadPayjp()
            .then(() => {
                if (cancelled || !window.Payjp || !cardEl.current) return;
                const instance = window.Payjp(payjp.publicKey as string);
                const card = instance.elements().create("card");
                card.mount(cardEl.current);
                payjpRef.current = { instance, card };
            })
            .catch(() => setCardError("カードの入力欄を読み込めませんでした。通信を確かめて開き直してください。"));
        return () => {
            cancelled = true;
        };
    }, [canBuy, payjp.publicKey, fake, count]);

    useEffect(() => {
        setNames((prev) => Array.from({ length: admissionCount }, (_, i) => prev[i] ?? (i === 0 ? buyer.name : "")));
    }, [admissionCount, buyer.name]);

    // 3D セキュア: 購入のあと戻ってきたら、本人認証のウィンドウを開き、閉じたらサーバーで仕上げる
    const [fakeTds, setFakeTds] = useState(false);
    const finishTds = (canceled: boolean) => {
        if (!pendingTds) return;
        setFakeTds(false);
        router.post(`/tickets/${event.id}/orders/${pendingTds.orderId}/three-d-secure`, { canceled }, { preserveScroll: true });
    };
    useEffect(() => {
        if (!pendingTds) return;
        if (fake) {
            setFakeTds(true);
            return;
        }
        if (payjp.publicKey === null) return;
        loadPayjp()
            .then(() => {
                const instance = window.Payjp?.(payjp.publicKey as string);
                if (!instance) throw new Error("payjp");
                return instance.openThreeDSecureDialog(pendingTds.chargeId);
            })
            .then(() => finishTds(false))
            .catch(() => finishTds(true));
        // 開くのは戻ってきたときの一度だけ
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [pendingTds?.chargeId]);

    const setQuantity = (t: TypeRow, n: number) => setQty((q) => ({ ...q, [t.id]: n }));

    const submit = async () => {
        setCardError(null);
        setServerCardErrorHidden(false);
        let token: string | null = null;
        if (needsCard && fake) {
            const digits = fakeCard.replace(/\s/g, "");
            token = digits === "4242424242424242" ? "tok_fake_ok" : digits === "4000002500003155" ? "tok_fake_tds" : "tok_fake_ng";
        } else if (needsCard) {
            if (!payjpRef.current) {
                setCardError("カードの入力欄がまだ読み込まれていません");
                return;
            }
            setBusy(true);
            const result = await payjpRef.current.instance.createToken(payjpRef.current.card);
            if (!result.id) {
                setBusy(false);
                setCardError(result.error?.message ?? "カードの情報を確かめてください");
                return;
            }
            token = result.id;
        }
        setBusy(true);
        router.post(
            `/tickets/${event.id}/purchase`,
            { quantities: qty, attendeeNames: names, name, email, agreed, token },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    return (
        <>
            <Head title={event.title || UNTITLED_EVENT} />
            <TicketCard className="mb-4 border-t-8 border-t-primary">
                <div className="flex items-start gap-2">
                    <Heading variant="display" className="flex-1">
                        {event.title || UNTITLED_EVENT}
                    </Heading>
                    {canManage && (
                        <Link href={`/tickets/${event.id}/manage`} className="inline-flex items-center gap-1 rounded-md px-2 py-1 text-sm hover:bg-accent">
                            <Settings className="size-4" aria-hidden />
                            管理
                        </Link>
                    )}
                </div>
                {(event.startsAt || event.venue) && (
                    <p className="mt-1 text-sm text-muted-foreground">
                        {formatDate(event.startsAt)}
                        {event.endsAt && ` 〜 ${formatDate(event.endsAt)}`}
                        {event.venue && `・${event.venue}`}
                    </p>
                )}
                {event.description && <p className="mt-4 whitespace-pre-wrap text-sm">{event.description}</p>}
            </TicketCard>

            {pendingTds && (
                <Notice>
                    カード会社の本人認証（3D セキュア）を待っています。開いたウィンドウで認証してください（{yen(pendingTds.amount)}）。
                    {!fakeTds && (
                        <button type="button" className="ml-2 text-link underline" onClick={() => finishTds(true)}>
                            やめる
                        </button>
                    )}
                </Notice>
            )}
            {fakeTds && pendingTds && (
                <TicketCard className="mb-4 border-dashed border-warning">
                    <p className="mb-3 text-sm">確認用の偽の本人認証です（Pay.jp の 3D セキュアのウィンドウの代わり）。</p>
                    <div className="flex gap-2">
                        <Button onClick={() => finishTds(false)} shape="pill" size="sm">
                            認証する
                        </Button>
                        <Button onClick={() => finishTds(true)} variant="outline" shape="pill" size="sm">
                            やめる
                        </Button>
                    </div>
                </TicketCard>
            )}
            {errors.card && count === 0 && <p className="mb-4 text-sm text-destructive">{errors.card}</p>}
            {!isBuyer && <Notice>このアカウント（AI アカウントなど）ではチケットを買えません。</Notice>}
            {isBuyer && !isAudience && <Notice>このチケットは「{event.group?.name}」のメンバーだけが買えます。</Notice>}
            {isBuyer && isAudience && !canBuy && <Notice>いまは販売していません。</Notice>}

            <TicketCard className="mb-4">
                <Heading as="h2" variant="label" className="mb-3">
                    券種
                </Heading>
                <p className="mb-3 text-xs text-muted-foreground">
                    一人 {event.maxPerMember} 枚まで{heldCount > 0 && `（持っている ${heldCount} 枚を含む。あと ${left} 枚）`}
                </p>
                <ul className="divide-y divide-border">
                    {types.map((t) => {
                        const max = Math.min(left, t.maxPerOrder ?? 50, t.remaining ?? 50);
                        const selling = canBuy && t.saleState === "on_sale";
                        return (
                            <li key={t.id} className="flex flex-wrap items-center gap-3 py-3">
                                <div className="min-w-0 flex-1">
                                    <p>{t.name}</p>
                                    {t.description && <p className="text-xs text-muted-foreground">{t.description}</p>}
                                    <p className="text-xs text-muted-foreground">
                                        {t.saleState !== "on_sale" && <span className="mr-2 rounded bg-accent px-1.5">{SALE_LABEL[t.saleState]}</span>}
                                        {t.remaining !== null && t.saleState === "on_sale" && t.remaining <= 20 && `残り ${t.remaining} 枚・`}
                                        {t.salesEndsAt && `${formatDate(t.salesEndsAt)} まで`}
                                        {t.saleState === "not_yet" && t.salesStartsAt && `${formatDate(t.salesStartsAt)} から`}
                                    </p>
                                </div>
                                <span className="w-20 text-right">{yen(t.price)}</span>
                                <select
                                    aria-label={`${t.name} の枚数`}
                                    disabled={!selling || max <= 0}
                                    className="rounded-md border border-input bg-background px-2 py-1"
                                    value={qty[t.id] ?? 0}
                                    onChange={(e) => setQuantity(t, Number(e.target.value))}
                                >
                                    {Array.from({ length: Math.max(0, max) + 1 }, (_, n) => (
                                        <option key={n} value={n}>
                                            {n}
                                        </option>
                                    ))}
                                </select>
                            </li>
                        );
                    })}
                </ul>
                {errors.quantities && <p className="mt-2 text-sm text-destructive">{errors.quantities}</p>}
            </TicketCard>

            {canBuy && count > 0 && (
                <TicketCard className="mb-4 space-y-4">
                    <div>
                        <Heading as="h2" variant="label" className="mb-2">
                            申し込む人
                        </Heading>
                        <label className="mb-2 block text-sm">
                            名前（本名）
                            <input className="mt-1 w-full rounded-md border border-input bg-background px-3 py-2" value={name} onChange={(e) => setName(e.target.value)} />
                        </label>
                        {errors.name && <p className="text-sm text-destructive">{errors.name}</p>}
                        <label className="block text-sm">
                            連絡先のメール
                            <input type="email" className="mt-1 w-full rounded-md border border-input bg-background px-3 py-2" value={email} onChange={(e) => setEmail(e.target.value)} />
                        </label>
                    </div>
                    {names.length > 1 && (
                        <div>
                            <Heading as="h3" variant="label" className="mb-2">
                                入場する人の名前（一枚ずつ）
                            </Heading>
                            {names.map((n, i) => (
                                <input
                                    key={i}
                                    aria-label={`${i + 1}枚目の名前`}
                                    className="mb-2 w-full rounded-md border border-input bg-background px-3 py-2"
                                    value={n}
                                    placeholder={`${i + 1}枚目`}
                                    onChange={(e) => setNames((prev) => prev.map((p, j) => (j === i ? e.target.value : p)))}
                                />
                            ))}
                        </div>
                    )}
                    {event.agreements.length > 0 && (
                        <div>
                            <Heading as="h3" variant="label" className="mb-2">
                                同意すること
                            </Heading>
                            {event.agreements.map((a, i) => (
                                <label key={i} className="mb-1 flex items-start gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        className="mt-1"
                                        checked={agreed.includes(i)}
                                        onChange={(e) => setAgreed((prev) => (e.target.checked ? [...prev, i] : prev.filter((x) => x !== i)))}
                                    />
                                    {a}
                                </label>
                            ))}
                            {errors.agreed && <p className="text-sm text-destructive">{errors.agreed}</p>}
                        </div>
                    )}
                    {event.refundPolicy && (
                        <details className="text-sm">
                            <summary className="cursor-pointer">キャンセル・払い戻し</summary>
                            <p className="mt-2 whitespace-pre-wrap text-muted-foreground">{event.refundPolicy}</p>
                        </details>
                    )}
                    {needsCard && (
                        <div>
                            <div className="mb-2 flex items-center gap-1">
                                <CreditCard className="size-4" aria-hidden />
                                <Heading as="h3" variant="label">
                                    カード
                                </Heading>
                            </div>
                            {payBlocked ? (
                                <Notice>{payjp.disabledReason}</Notice>
                            ) : fake ? (
                                <div className="rounded-md border border-dashed border-warning bg-warning/10 p-3">
                                    <p className="mb-2 text-xs">確認用の偽の決済です（Pay.jp には送りません）。4242 4242 4242 4242 で成功、4000 0025 0000 3155 で本人認証（3D セキュア）を挟んで成功、ほかの番号は断られます。</p>
                                    <input aria-label="カード番号（偽の決済）" inputMode="numeric" className="w-full rounded-md border border-input bg-background px-3 py-2 font-mono" value={fakeCard} placeholder="4242 4242 4242 4242" onChange={(e) => {
                                            setFakeCard(e.target.value);
                                            setCardError(null);
                                            setServerCardErrorHidden(true);
                                        }} />
                                </div>
                            ) : (
                                <div ref={cardEl} className="rounded-md border border-input bg-background px-3 py-3" />
                            )}
                            {(cardError || (errors.card && !serverCardErrorHidden)) && <p className="mt-2 text-sm text-destructive">{cardError ?? errors.card}</p>}
                        </div>
                    )}
                    <div className="flex items-center justify-between border-t border-border pt-4">
                        <span className="text-lg">合計 {yen(total)}</span>
                        <Button onClick={submit} loading={busy} disabled={payBlocked || !allAgreed || name.trim() === ""} shape="pill">
                            {needsCard ? `${yen(total)} を支払って買う` : "申し込む"}
                        </Button>
                    </div>
                </TicketCard>
            )}

            {talkOn && event.status !== "draft" && (
                <TicketCard>
                    <KitTalk href={`/tickets/${event.id}`} />
                </TicketCard>
            )}
        </>
    );
}

TicketShow.layout = () => TicketsShell;

function Notice({ children }: { children: React.ReactNode }) {
    return (
        <p className="mb-4 flex items-start gap-2 rounded-lg border border-warning/40 bg-warning/10 px-4 py-3 text-sm">
            <AlertTriangle className="mt-0.5 size-4 shrink-0 text-warning-foreground" aria-hidden />
            <span>{children}</span>
        </p>
    );
}

import type { PageProps } from "@/types";
import { Head, Link, router, usePage } from "@inertiajs/react";
import { ArrowDown, ArrowUp, Download, Plus, Trash2 } from "lucide-react";
import { useState } from "react";
import { useConfirm } from "@/components/confirm-dialog";
import { TicketCard, TicketsShell } from "@/components/priv8-tickets-shell";
import { Button } from "@/components/ui/button";
import { Heading } from "@/components/ui/heading";
import type { EventStatus, OrderRow, PublicEvent, TypeRow } from "./types";
import { formatDate, SALE_LABEL, STATUS_LABEL, UNTITLED_EVENT, yen } from "./types";

type Props = PageProps & {
    event: PublicEvent & { groupId: number | null; rawStatus: EventStatus };
    types: TypeRow[];
    orders: OrderRow[];
    totals: { amount: number; tickets: number };
    payjpReady: boolean;
    errors?: Record<string, string>;
};

type TypeDraft = {
    id: number | null;
    name: string;
    description: string;
    price: string;
    capacity: string;
    maxPerOrder: string;
    salesStartsAt: string;
    salesEndsAt: string;
    admission: boolean;
    hidden: boolean;
    sold: number;
};

/** ISO → <input type="datetime-local"> の値（日本時間） */
function toLocal(iso: string | null): string {
    if (!iso) return "";
    const d = new Date(new Date(iso).getTime() + 9 * 3600 * 1000);
    return d.toISOString().slice(0, 16);
}
/** <input type="datetime-local">（日本時間）→ サーバーに送る値 */
function fromLocal(v: string): string | null {
    return v === "" ? null : `${v}:00+09:00`;
}

const input = "w-full rounded-md border border-input bg-background px-3 py-2 text-sm";

/** priv8: イベントと券種の管理（/tickets/{id}/manage）。サイト管理者・作った人・グループの管理者。 */
export default function TicketManage() {
    const { event, types, orders, totals, payjpReady, errors = {} } = usePage<Props>().props;
    const [title, setTitle] = useState(event.title);
    const [description, setDescription] = useState(event.description);
    const [venue, setVenue] = useState(event.venue ?? "");
    const [startsAt, setStartsAt] = useState(toLocal(event.startsAt));
    const [endsAt, setEndsAt] = useState(toLocal(event.endsAt));
    const [audience, setAudience] = useState(event.audience);
    const [maxPerMember, setMaxPerMember] = useState(String(event.maxPerMember));
    const [agreements, setAgreements] = useState(event.agreements.join("\n"));
    const [refundPolicy, setRefundPolicy] = useState(event.refundPolicy);
    const [rows, setRows] = useState<TypeDraft[]>(
        types.map((t) => ({
            id: t.id,
            name: t.name,
            description: t.description,
            price: String(t.price),
            capacity: t.capacity === null ? "" : String(t.capacity),
            maxPerOrder: t.maxPerOrder === null ? "" : String(t.maxPerOrder),
            salesStartsAt: toLocal(t.salesStartsAt),
            salesEndsAt: toLocal(t.salesEndsAt),
            admission: t.admission,
            hidden: t.hidden ?? false,
            sold: t.sold ?? 0,
        })),
    );
    const [saving, setSaving] = useState(false);
    const [code, setCode] = useState("");
    const confirm = useConfirm();
    const [reasons, setReasons] = useState<Record<number, string>>({});
    const refund = async (o: OrderRow) => {
        const ok = await confirm({
            title: `注文 ${o.id} を取り消して払い戻しますか？`,
            description: o.amount > 0 ? `Pay.jp で ${yen(o.amount)} を全額払い戻し、チケット ${o.tickets.length} 枚を使えなくします。元に戻せません。` : `無料の申し込みを取り消し、チケット ${o.tickets.length} 枚を使えなくします。`,
            confirmLabel: "払い戻す",
            danger: true,
        });
        if (!ok) return;
        router.post(`/tickets/${event.id}/orders/${o.id}/refund`, { reason: reasons[o.id] ?? "" }, { preserveScroll: true });
    };

    const update = (i: number, patch: Partial<TypeDraft>) => setRows((r) => r.map((row, j) => (j === i ? { ...row, ...patch } : row)));
    const move = (i: number, d: number) =>
        setRows((r) => {
            const next = [...r];
            const [x] = next.splice(i, 1);
            if (x === undefined) return r;
            next.splice(Math.max(0, Math.min(next.length, i + d)), 0, x);
            return next;
        });

    const save = () => {
        setSaving(true);
        router.post(
            `/tickets/${event.id}/manage`,
            {
                title,
                description,
                venue,
                startsAt: fromLocal(startsAt),
                endsAt: fromLocal(endsAt),
                audience,
                maxPerMember: Number(maxPerMember),
                agreements: agreements.split("\n"),
                refundPolicy,
                types: rows.map((r) => ({
                    id: r.id,
                    name: r.name,
                    description: r.description,
                    price: Number(r.price || 0),
                    capacity: r.capacity === "" ? null : Number(r.capacity),
                    maxPerOrder: r.maxPerOrder === "" ? null : Number(r.maxPerOrder),
                    salesStartsAt: fromLocal(r.salesStartsAt),
                    salesEndsAt: fromLocal(r.salesEndsAt),
                    admission: r.admission,
                    hidden: r.hidden,
                })),
            },
            { preserveScroll: true, onFinish: () => setSaving(false) },
        );
    };

    const setStatus = (status: EventStatus) => router.post(`/tickets/${event.id}/status`, { status }, { preserveScroll: true });
    const checkin = () => router.post(`/tickets/${event.id}/checkin`, { code }, { preserveScroll: true, onSuccess: () => setCode("") });

    return (
        <>
            <Head title={`管理: ${event.title || UNTITLED_EVENT}`} />
            <div className="mb-4 flex flex-wrap items-center gap-2">
                <Heading variant="display" className="min-w-0 flex-1 truncate">
                    {event.title || UNTITLED_EVENT}
                </Heading>
                <span className="rounded-full bg-accent px-3 py-1 text-sm">{STATUS_LABEL[event.status]}</span>
                <Link href={`/tickets/${event.id}`} className="rounded-md px-2 py-1 text-sm hover:bg-accent">
                    買う画面を見る
                </Link>
            </div>
            {!payjpReady && (
                <p className="mb-4 rounded-lg border border-warning/40 bg-warning/10 px-4 py-3 text-sm">
                    Pay.jp の鍵（.env の PAYJP_PUBLIC_KEY・PAYJP_SECRET_KEY）が無いので、有料の券種は買えません（無料の券種は申し込めます）。
                </p>
            )}
            <div className="mb-6 flex flex-wrap gap-2">
                {event.rawStatus !== "open" && (
                    <Button onClick={() => setStatus("open")} shape="pill">
                        販売を始める
                    </Button>
                )}
                {event.rawStatus === "open" && (
                    <Button onClick={() => setStatus("closed")} variant="outline" shape="pill">
                        販売を止める
                    </Button>
                )}
                {event.rawStatus === "closed" && (
                    <Button onClick={() => setStatus("draft")} variant="ghost" shape="pill">
                        下書きに戻す
                    </Button>
                )}
                {errors.status && <p className="text-sm text-destructive">{errors.status}</p>}
            </div>

            <TicketCard className="mb-4 space-y-3">
                <Heading as="h2" variant="label">
                    イベント
                </Heading>
                <label className="block text-sm">
                    名前
                    <input className={input} value={title} onChange={(e) => setTitle(e.target.value)} placeholder="湖畔の手づくり祭" />
                </label>
                {errors.title && <p className="text-sm text-destructive">{errors.title}</p>}
                <label className="block text-sm">
                    説明
                    <textarea className={input} rows={4} value={description} onChange={(e) => setDescription(e.target.value)} />
                </label>
                <label className="block text-sm">
                    会場
                    <input className={input} value={venue} onChange={(e) => setVenue(e.target.value)} placeholder="湖畔公園 芝生広場" />
                </label>
                <div className="grid gap-3 sm:grid-cols-2">
                    <label className="block text-sm">
                        始まり
                        <input type="datetime-local" className={input} value={startsAt} onChange={(e) => setStartsAt(e.target.value)} />
                    </label>
                    <label className="block text-sm">
                        終わり（過ぎると販売も終わる）
                        <input type="datetime-local" className={input} value={endsAt} onChange={(e) => setEndsAt(e.target.value)} />
                    </label>
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    <label className="block text-sm">
                        買える人
                        <select className={input} value={audience} onChange={(e) => setAudience(e.target.value as "members" | "group")}>
                            <option value="members">SNS のメンバー全員</option>
                            {event.groupId !== null && <option value="group">{event.group?.name} のメンバーだけ</option>}
                        </select>
                    </label>
                    <label className="block text-sm">
                        一人の上限（全券種の合計）
                        <input type="number" min={1} max={50} className={input} value={maxPerMember} onChange={(e) => setMaxPerMember(e.target.value)} />
                    </label>
                </div>
                <label className="block text-sm">
                    同意してもらうこと（1行に1つ。全部にチェックしないと買えない）
                    <textarea className={input} rows={5} value={agreements} onChange={(e) => setAgreements(e.target.value)} />
                </label>
                <label className="block text-sm">
                    キャンセル・払い戻し
                    <textarea className={input} rows={3} value={refundPolicy} onChange={(e) => setRefundPolicy(e.target.value)} />
                </label>
            </TicketCard>

            <TicketCard className="mb-4">
                <Heading as="h2" variant="label" className="mb-3">
                    券種
                </Heading>
                <div className="space-y-4">
                    {rows.map((r, i) => (
                        <div key={r.id ?? `new-${i}`} className="rounded-lg border border-border p-3">
                            <div className="mb-2 flex items-center gap-2">
                                <input aria-label="券種の名前" className={`${input} flex-1`} value={r.name} onChange={(e) => update(i, { name: e.target.value })} />
                                <button type="button" aria-label="上へ" onClick={() => move(i, -1)} className="rounded p-1 hover:bg-accent">
                                    <ArrowUp className="size-4" />
                                </button>
                                <button type="button" aria-label="下へ" onClick={() => move(i, 1)} className="rounded p-1 hover:bg-accent">
                                    <ArrowDown className="size-4" />
                                </button>
                                <button type="button" aria-label="消す" onClick={() => setRows((rs) => rs.filter((_, j) => j !== i))} className="rounded p-1 text-destructive hover:bg-accent">
                                    <Trash2 className="size-4" />
                                </button>
                            </div>
                            {errors[`types.${i}.name`] && <p className="text-sm text-destructive">{errors[`types.${i}.name`]}</p>}
                            <input aria-label="説明" className={`${input} mb-2`} value={r.description} placeholder="説明（条件など）" onChange={(e) => update(i, { description: e.target.value })} />
                            <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                                <label className="text-xs">
                                    値段（円、0 は無料）
                                    <input type="number" min={0} className={input} value={r.price} onChange={(e) => update(i, { price: e.target.value })} />
                                </label>
                                <label className="text-xs">
                                    発売数（空は上限なし）
                                    <input type="number" min={0} className={input} value={r.capacity} onChange={(e) => update(i, { capacity: e.target.value })} />
                                </label>
                                <label className="text-xs">
                                    一度に買える枚数
                                    <input type="number" min={1} className={input} value={r.maxPerOrder} onChange={(e) => update(i, { maxPerOrder: e.target.value })} />
                                </label>
                                <label className="text-xs">
                                    販売の始まり
                                    <input type="datetime-local" className={input} value={r.salesStartsAt} onChange={(e) => update(i, { salesStartsAt: e.target.value })} />
                                </label>
                                <label className="text-xs">
                                    販売の終わり（早割の締め切りなど）
                                    <input type="datetime-local" className={input} value={r.salesEndsAt} onChange={(e) => update(i, { salesEndsAt: e.target.value })} />
                                </label>
                                <div className="flex flex-col justify-end gap-1 text-xs">
                                    <label className="flex items-center gap-1">
                                        <input type="checkbox" checked={r.admission} onChange={(e) => update(i, { admission: e.target.checked })} />
                                        入場券（外すと駐車券などの付帯券）
                                    </label>
                                    <label className="flex items-center gap-1">
                                        <input type="checkbox" checked={r.hidden} onChange={(e) => update(i, { hidden: e.target.checked })} />
                                        隠す
                                    </label>
                                </div>
                            </div>
                            {errors[`types.${i}.price`] && <p className="text-sm text-destructive">{errors[`types.${i}.price`]}</p>}
                            {r.id !== null && (
                                <p className="mt-2 text-xs text-muted-foreground">
                                    売れた（押さえ中を含む）{r.sold} 枚
                                    {types.find((t) => t.id === r.id) && `・${SALE_LABEL[types.find((t) => t.id === r.id)!.saleState]}`}
                                    {r.sold > 0 && "（消すと、隠すだけになります）"}
                                </p>
                            )}
                        </div>
                    ))}
                </div>
                <Button
                    variant="outline"
                    shape="pill"
                    className="mt-3"
                    onClick={() =>
                        setRows((rs) => [...rs, { id: null, name: "", description: "", price: "0", capacity: "", maxPerOrder: "", salesStartsAt: "", salesEndsAt: "", admission: true, hidden: false, sold: 0 }])
                    }
                >
                    <Plus className="size-4" aria-hidden />
                    券種を足す
                </Button>
                {errors.types && <p className="mt-2 text-sm text-destructive">{errors.types}</p>}
            </TicketCard>

            <div className="sticky bottom-3 z-10 mb-8 flex justify-end">
                <Button onClick={save} loading={saving} shape="pill" elevated>
                    保存する
                </Button>
            </div>

            <TicketCard className="mb-4">
                <Heading as="h2" variant="label" className="mb-2">
                    入口（番号で入場済みにする）
                </Heading>
                <div className="flex gap-2">
                    <input className={`${input} flex-1 font-mono uppercase`} value={code} placeholder="T-XXXX-XXXX" onChange={(e) => setCode(e.target.value)} onKeyDown={(e) => e.key === "Enter" && checkin()} />
                    <Button onClick={checkin} disabled={code.trim() === ""}>
                        入場
                    </Button>
                </div>
            </TicketCard>

            <TicketCard>
                <div className="mb-2 flex items-center gap-2">
                    <Heading as="h2" variant="label" className="flex-1">
                        売れたチケット（{totals.tickets} 枚・{yen(totals.amount)}）
                    </Heading>
                    <a href={`/tickets/${event.id}/tickets.csv`} className="inline-flex items-center gap-1 rounded-md px-2 py-1 text-sm hover:bg-accent">
                        <Download className="size-4" aria-hidden />
                        CSV
                    </a>
                </div>
                {errors.refund && <p className="mb-2 text-sm text-destructive">{errors.refund}</p>}
                {orders.length === 0 ? (
                    <p className="text-sm text-muted-foreground">まだありません</p>
                ) : (
                    <ul className="divide-y divide-border text-sm">
                        {orders.map((o) => (
                            <li key={o.id} className={o.status === "refunded" ? "py-2 text-muted-foreground" : "py-2"}>
                                <p className="flex justify-between">
                                    <span>
                                        #{o.id} {o.name}
                                        {o.member && <span className="text-muted-foreground">（{o.member.name}）</span>}
                                        {o.status === "refunded" && <span className="ml-2 rounded bg-accent px-1.5 text-xs">払い戻し済み</span>}
                                    </span>
                                    <span>{yen(o.amount)}</span>
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    {formatDate(o.paidAt)}・
                                    {o.tickets.map((t) => `${t.type}${t.attendeeName ? `（${t.attendeeName}）` : ""}${t.holder ? `→ ${t.holder} さんに譲渡` : ""} ${t.code}${t.checkedInAt ? " ✓" : ""}`).join(" / ")}
                                </p>
                                {o.status === "refunded" ? (
                                    <p className="text-xs">
                                        {formatDate(o.refundedAt)} に払い戻し{o.refundReason ? `（${o.refundReason}）` : ""}
                                    </p>
                                ) : (
                                    !o.tickets.some((t) => t.checkedInAt) && (
                                        <div className="mt-1 flex gap-2">
                                            <input
                                                aria-label={`注文 ${o.id} の払い戻しの理由`}
                                                className="min-w-0 flex-1 rounded-md border border-input bg-background px-2 py-1 text-xs"
                                                placeholder="払い戻しの理由（買った人へのメールに入る）"
                                                value={reasons[o.id] ?? ""}
                                                onChange={(e) => setReasons((r) => ({ ...r, [o.id]: e.target.value }))}
                                            />
                                            <Button variant="destructive" size="sm" onClick={() => refund(o)}>
                                                払い戻す
                                            </Button>
                                        </div>
                                    )
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </TicketCard>
        </>
    );
}

TicketManage.layout = () => TicketsShell;

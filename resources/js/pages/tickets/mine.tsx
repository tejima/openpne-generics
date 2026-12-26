import type { PageProps } from "@/types";
import { Head, Link, router, usePage } from "@inertiajs/react";
import { CheckCircle2, Gift, Send } from "lucide-react";
import { useEffect, useState } from "react";
import { useConfirm } from "@/components/confirm-dialog";
import { TicketCard, TicketsShell } from "@/components/priv8-tickets-shell";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { Heading } from "@/components/ui/heading";
import { kitMembersEndpoint, type KitMember } from "@/lib/priv8-kit";
import type { MemberRef } from "../forms/types";
import { formatDate, yen } from "./types";

type MyTicket = {
    id: number;
    code: string;
    /** 番号の QR（SVG の data: URL、サーバーで作る） */
    qr: string;
    attendeeName: string | null;
    price: number;
    type: string | null;
    admission: boolean;
    checkedInAt: string | null;
    event: { id: number; title: string; startsAt: string | null; venue: string | null } | null;
    orderId: number;
};

type Incoming = {
    id: number;
    from: MemberRef | null;
    type: string | null;
    admission: boolean;
    event: { id: number; title: string; startsAt: string | null } | null;
};

type Props = PageProps & {
    tickets: MyTicket[];
    justOrdered: number | null;
    /** 自分が申し出ている譲渡（チケットの id → 申し出） */
    outgoing: Record<string, { id: number; to: MemberRef | null }>;
    incoming: Incoming[];
    me: string;
    errors?: Record<string, string>;
};

/**
 * priv8: 自分のチケット（/tickets/mine）。入口では QR か番号を見せる（会場は電波が弱いので、スクリーンショットを勧める）。
 * ほかのメンバーに譲る（受け取る側が承諾したら持ち主が替わり、番号が新しくなる）。届いた譲渡を受け取る・断る。
 */
export default function MyTickets() {
    const { tickets, justOrdered, outgoing, incoming, me, errors = {} } = usePage<Props>().props;
    const confirm = useConfirm();
    const [giving, setGiving] = useState<MyTicket | null>(null);

    const cancelTransfer = async (id: number) => {
        if (!(await confirm({ title: "譲渡の申し出を取り消しますか？", confirmLabel: "取り消す" }))) return;
        router.post(`/tickets/transfers/${id}/cancel`, {}, { preserveScroll: true });
    };

    return (
        <>
            <Head title="自分のチケット" />
            <Heading variant="display" className="mb-2">
                自分のチケット
            </Heading>
            {justOrdered !== null && (
                <p role="status" className="mb-4 flex items-center gap-2 rounded-lg border border-primary/40 bg-primary/10 px-4 py-3 text-sm">
                    <CheckCircle2 className="size-4 text-primary" aria-hidden />
                    購入しました（注文 {justOrdered}）。確認のメールを送りました。入口でこの画面の QR か番号を見せてください。
                </p>
            )}
            {errors.transfer && (
                <p role="alert" className="mb-4 rounded-lg border border-destructive/40 bg-destructive/10 px-4 py-2 text-sm text-destructive">
                    {errors.transfer}
                </p>
            )}

            {incoming.length > 0 && (
                <section className="mb-6 space-y-3">
                    <Heading as="h2" variant="label">
                        受け取りを待っているチケット
                    </Heading>
                    {incoming.map((t) => (
                        <IncomingCard key={t.id} transfer={t} me={me} />
                    ))}
                </section>
            )}

            <p className="mb-6 text-sm text-muted-foreground">会場は電波が弱いので、この画面のスクリーンショットを保存しておいてください。</p>
            {tickets.length === 0 ? (
                <p className="rounded-xl border border-dashed border-border px-4 py-6 text-center text-sm text-muted-foreground">
                    まだチケットはありません。<Link href="/tickets" className="text-link underline">チケットを探す</Link>
                </p>
            ) : (
                <div className="grid gap-4 sm:grid-cols-2">
                    {tickets.map((t) => {
                        const offer = outgoing[String(t.id)];
                        return (
                            <TicketCard key={t.id} className={t.orderId === justOrdered ? "ring-2 ring-primary" : ""}>
                                <p className="text-xs text-muted-foreground">{t.event?.title}</p>
                                <p className="text-lg">{t.type}</p>
                                {t.event?.startsAt && <p className="text-xs text-muted-foreground">{formatDate(t.event.startsAt)}{t.event.venue ? `・${t.event.venue}` : ""}</p>}
                                <img src={t.qr} alt={`チケットの番号 ${t.code} の QR`} className="mx-auto mt-4 size-44 rounded-md" />
                                <p className="mb-4 mt-2 rounded-lg bg-accent py-2 text-center font-mono text-xl tracking-widest" aria-label="チケットの番号">
                                    {t.code}
                                </p>
                                <p className="flex justify-between text-sm">
                                    <span>{t.attendeeName ?? (t.admission ? "" : "付帯券")}</span>
                                    <span>{yen(t.price)}</span>
                                </p>
                                {t.checkedInAt ? (
                                    <p className="mt-2 text-xs text-primary">入場済み（{formatDate(t.checkedInAt)}）</p>
                                ) : offer ? (
                                    <p className="mt-3 flex items-center justify-between gap-2 rounded-md bg-accent px-3 py-2 text-xs">
                                        <span>{offer.to?.name ?? "メンバー"} さんに譲渡を申し出ています</span>
                                        <button type="button" className="text-link underline" onClick={() => cancelTransfer(offer.id)}>
                                            取り消す
                                        </button>
                                    </p>
                                ) : (
                                    <button type="button" className="mt-3 inline-flex items-center gap-1 text-xs text-link underline" onClick={() => setGiving(t)}>
                                        <Send className="size-3.5" aria-hidden />
                                        ほかのメンバーに譲る
                                    </button>
                                )}
                            </TicketCard>
                        );
                    })}
                </div>
            )}
            {giving && <GiveDialog ticket={giving} onClose={() => setGiving(null)} />}
        </>
    );
}

MyTickets.layout = () => TicketsShell;

function IncomingCard({ transfer, me }: { transfer: Incoming; me: string }) {
    const [name, setName] = useState(me);
    const [busy, setBusy] = useState(false);
    const answer = (accept: boolean) => {
        setBusy(true);
        router.post(`/tickets/transfers/${transfer.id}/${accept ? "accept" : "decline"}`, accept ? { attendeeName: name } : {}, {
            preserveScroll: true,
            onFinish: () => setBusy(false),
        });
    };

    return (
        <TicketCard className="border-primary/40">
            <p className="flex items-center gap-2 text-sm">
                <Gift className="size-4 text-primary" aria-hidden />
                {transfer.from?.name ?? "メンバー"} さんから「{transfer.event?.title}」のチケット（{transfer.type}）が届いています
            </p>
            {transfer.admission && (
                <label className="mt-3 block text-sm">
                    入場する人の名前
                    <input className="mt-1 w-full rounded-md border border-input bg-background px-3 py-2" value={name} onChange={(e) => setName(e.target.value)} />
                </label>
            )}
            <div className="mt-3 flex gap-2">
                <Button onClick={() => answer(true)} loading={busy} shape="pill" size="sm">
                    受け取る
                </Button>
                <Button onClick={() => answer(false)} disabled={busy} variant="outline" shape="pill" size="sm">
                    断る
                </Button>
            </div>
            <p className="mt-2 text-xs text-muted-foreground">受け取ると番号と QR が新しくなり、あなたのチケットになります。お金のやり取りはこの画面では扱いません。</p>
        </TicketCard>
    );
}

/** 譲る相手を SNS のメンバーから選ぶ（@ の候補と同じ /kit/members）。 */
function GiveDialog({ ticket, onClose }: { ticket: MyTicket; onClose: () => void }) {
    const [q, setQ] = useState("");
    const [candidates, setCandidates] = useState<KitMember[]>([]);
    const [picked, setPicked] = useState<KitMember | null>(null);
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        if (q.trim() === "") {
            setCandidates([]);
            return;
        }
        const ctl = new AbortController();
        const timer = window.setTimeout(() => {
            fetch(`${kitMembersEndpoint()}?q=${encodeURIComponent(q.trim())}`, { headers: { Accept: "application/json" }, signal: ctl.signal })
                .then((r) => (r.ok ? r.json() : { candidates: [] }))
                .then((body: { candidates?: KitMember[] }) => setCandidates(body.candidates ?? []))
                .catch(() => undefined);
        }, 200);
        return () => {
            ctl.abort();
            window.clearTimeout(timer);
        };
    }, [q]);

    const send = () => {
        if (!picked) return;
        setBusy(true);
        router.post(`/tickets/mine/${ticket.id}/transfer`, { toMemberId: picked.id }, { preserveScroll: true, onFinish: () => setBusy(false), onSuccess: onClose });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent closeLabel="閉じる">
                <DialogTitle className="mb-1">チケットを譲る</DialogTitle>
                <DialogDescription className="mb-3">
                    {ticket.type}（{ticket.code}）。相手が受け取るまでは、あなたのまま使えます。定価より高く売らないでください。
                </DialogDescription>
                {picked ? (
                    <p className="mb-3 flex items-center justify-between rounded-md bg-accent px-3 py-2 text-sm">
                        <span>{picked.displayName} さんに譲る</span>
                        <button type="button" className="text-link underline" onClick={() => setPicked(null)}>
                            選び直す
                        </button>
                    </p>
                ) : (
                    <>
                        <input
                            aria-label="譲る相手の名前"
                            autoFocus
                            className="mb-2 w-full rounded-md border border-input bg-background px-3 py-2"
                            placeholder="名前で探す"
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                        />
                        <ul className="mb-3 max-h-48 overflow-y-auto">
                            {candidates.map((c) => (
                                <li key={c.id}>
                                    <button type="button" className="w-full rounded px-2 py-1.5 text-left text-sm hover:bg-accent" onClick={() => setPicked(c)}>
                                        {c.displayName}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </>
                )}
                <div className="flex justify-end gap-2">
                    <Button variant="ghost" onClick={onClose}>
                        やめる
                    </Button>
                    <Button onClick={send} disabled={!picked} loading={busy}>
                        譲渡を申し出る
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}

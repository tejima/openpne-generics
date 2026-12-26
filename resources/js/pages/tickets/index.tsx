import type { PageProps } from "@/types";
import { Head, Link, router, usePage } from "@inertiajs/react";
import { CalendarDays, Plus, Ticket } from "lucide-react";
import { useState } from "react";
import { TicketsShell } from "@/components/priv8-tickets-shell";
import { Button } from "@/components/ui/button";
import { Heading } from "@/components/ui/heading";
import type { EventRow } from "./types";
import { formatDate, STATUS_LABEL, UNTITLED_EVENT } from "./types";

type Props = PageProps & {
    events: EventRow[];
    manageable: EventRow[];
    myTicketCount: number;
    canCreateSite: boolean;
    creatableGroups: { id: number; name: string }[];
};

/** priv8: チケットの一覧（/tickets）。販売中のイベント、自分が管理するイベント。 */
export default function TicketsIndex() {
    const { events, manageable, myTicketCount, canCreateSite, creatableGroups } = usePage<Props>().props;
    const [creating, setCreating] = useState(false);
    const [groupId, setGroupId] = useState<number | null>(canCreateSite ? null : (creatableGroups[0]?.id ?? null));
    const canCreate = canCreateSite || creatableGroups.length > 0;

    const create = () => {
        setCreating(true);
        router.post("/tickets/create", { groupId }, { onFinish: () => setCreating(false) });
    };

    return (
        <>
            <Head title="Tickets" />
            <div className="mb-6 flex flex-wrap items-center gap-3">
                <div className="min-w-0 flex-1">
                    <Heading variant="display">Tickets</Heading>
                    <p className="text-sm text-muted-foreground">メンバーだけが買えるチケット</p>
                </div>
                <Link href="/tickets/mine" className="inline-flex items-center gap-1.5 rounded-full border border-border px-4 py-2 text-sm hover:bg-accent">
                    <Ticket className="size-4" aria-hidden />
                    自分のチケット（{myTicketCount}）
                </Link>
            </div>

            <Section title="チケットを買えるイベント" empty="いま販売しているイベントはありません">
                {events.map((e) => (
                    <Row key={e.id} event={e} href={`/tickets/${e.id}`} />
                ))}
            </Section>

            {canCreate && (
                <section className="mb-8">
                    <div className="mb-2 flex flex-wrap items-center gap-2">
                        <Heading as="h2" variant="label" className="flex-1">
                            管理するイベント
                        </Heading>
                        {(creatableGroups.length > 0) && (
                            <select
                                aria-label="どこのイベントにするか"
                                className="rounded-md border border-input bg-background px-2 py-1 text-sm"
                                value={groupId ?? ""}
                                onChange={(ev) => setGroupId(ev.target.value === "" ? null : Number(ev.target.value))}
                            >
                                {canCreateSite && <option value="">サイト全体</option>}
                                {creatableGroups.map((g) => (
                                    <option key={g.id} value={g.id}>
                                        {g.name}
                                    </option>
                                ))}
                            </select>
                        )}
                        <Button onClick={create} loading={creating} shape="pill" size="sm">
                            <Plus className="size-4" aria-hidden />
                            新しいイベント
                        </Button>
                    </div>
                    {manageable.length === 0 ? (
                        <p className="rounded-xl border border-dashed border-border px-4 py-6 text-center text-sm text-muted-foreground">
                            まだありません。「新しいイベント」から作れます（券種の見本が入ります）
                        </p>
                    ) : (
                        <ul className="overflow-hidden rounded-xl border border-border bg-card shadow-sm">
                            {manageable.map((e) => (
                                <Row key={e.id} event={e} href={`/tickets/${e.id}/manage`} />
                            ))}
                        </ul>
                    )}
                </section>
            )}
        </>
    );
}

TicketsIndex.layout = () => TicketsShell;

function Section({ title, empty, children }: { title: string; empty: string; children: React.ReactNode[] }) {
    return (
        <section className="mb-8">
            <Heading as="h2" variant="label" className="mb-2">
                {title}
            </Heading>
            {children.length === 0 ? (
                <p className="rounded-xl border border-dashed border-border px-4 py-6 text-center text-sm text-muted-foreground">{empty}</p>
            ) : (
                <ul className="overflow-hidden rounded-xl border border-border bg-card shadow-sm">{children}</ul>
            )}
        </section>
    );
}

function Row({ event, href }: { event: EventRow; href: string }) {
    return (
        <li className="border-b border-border last:border-b-0">
            <Link href={href} className="flex min-h-14 items-center gap-3 px-4 py-3 hover:bg-accent/60">
                <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-accent text-primary">
                    <CalendarDays className="size-4" aria-hidden />
                </span>
                <span className="min-w-0 flex-1">
                    <span className="block truncate">{event.title || UNTITLED_EVENT}</span>
                    <span className="flex flex-wrap gap-x-1.5 text-xs text-muted-foreground">
                        {event.startsAt && <span>{formatDate(event.startsAt)}</span>}
                        {event.venue && <span>・ {event.venue}</span>}
                        {event.group && <span>・ {event.group.name}</span>}
                    </span>
                </span>
                <span className="shrink-0 rounded-full bg-accent px-2 py-0.5 text-xs">{STATUS_LABEL[event.status]}</span>
            </Link>
        </li>
    );
}

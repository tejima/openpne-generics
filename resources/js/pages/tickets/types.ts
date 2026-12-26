import { formatAbsolute } from "@/lib/date";
import type { MemberRef } from "../forms/types";

export type EventStatus = "draft" | "open" | "closed";
export type SaleState = "on_sale" | "not_yet" | "ended" | "sold_out";

export type EventRow = {
    id: number;
    title: string;
    status: EventStatus;
    venue: string | null;
    startsAt: string | null;
    endsAt: string | null;
    group: { id: number; name: string } | null;
};

export type PublicEvent = EventRow & {
    description: string;
    maxPerMember: number;
    agreements: string[];
    refundPolicy: string;
    audience: "members" | "group";
};

export type TypeRow = {
    id: number;
    name: string;
    description: string;
    price: number;
    capacity: number | null;
    remaining: number | null;
    maxPerOrder: number | null;
    salesStartsAt: string | null;
    salesEndsAt: string | null;
    admission: boolean;
    saleState: SaleState;
    hidden?: boolean;
    sold?: number;
};

export const UNTITLED_EVENT = "無題のイベント";

export const STATUS_LABEL: Record<EventStatus, string> = {
    draft: "下書き",
    open: "販売中",
    closed: "販売終了",
};

export const SALE_LABEL: Record<SaleState, string> = {
    on_sale: "販売中",
    not_yet: "販売前",
    ended: "販売終了",
    sold_out: "売り切れ",
};

export function yen(n: number): string {
    return n === 0 ? "無料" : `¥${new Intl.NumberFormat("ja-JP").format(n)}`;
}

/** チケットの日時は会場（日本）の時刻で出す */
export function formatDate(iso: string | null): string {
    return iso ? formatAbsolute(iso, { locale: "ja", timeZone: "Asia/Tokyo" }) : "";
}

export type OrderRow = {
    id: number;
    member: MemberRef | null;
    name: string;
    amount: number;
    status: "paid" | "refunded";
    paidAt: string | null;
    refundedAt: string | null;
    refundReason: string | null;
    /** holder: 譲渡されて、いまの持ち主が買った人でないときの名前 */
    tickets: { code: string; type: string | null; attendeeName: string | null; checkedInAt: string | null; holder: string | null }[];
};

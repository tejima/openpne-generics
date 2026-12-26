/**
 * priv8: 当番（flow-shifts）。時間の枠に役目と人数を足したもの。
 * サーバー（FlowShiftController::index）が「足りない順」に並べた回を渡す。
 */
export type ShiftStatus = 'pending' | 'confirmed' | 'declined' | 'no_show' | 'refused';

export interface ShiftWords {
    shift: string;
    rota: string;
    steward: string;
}

export interface ShiftRota {
    id: number;
    title: string;
    description: string;
    phase: 'build' | 'event' | 'strike' | null;
    needsApproval: boolean;
    weight: number;
    stewardId: number | null;
    stewardName: string | null;
}

export interface ShiftSignup {
    id: number;
    memberId: number;
    name: string;
    status: ShiftStatus;
    assigned: boolean;
    reason: string | null;
}

export interface ShiftItem {
    slotId: number;
    scheduledAt: string;
    startsAt: string;
    endsAt: string;
    title: string;
    rota: { id: number; title: string; weight: number; needsApproval: boolean; stewardId: number | null } | null;
    min: number;
    max: number | null;
    confirmed: number;
    pending: number;
    short: number;
    started: boolean;
    ended: boolean;
    mine: ShiftStatus | null;
    canSteward: boolean;
    signups: ShiftSignup[];
}

export interface ShiftState {
    words: ShiftWords;
    canManage: boolean;
    rotas: ShiftRota[];
    board: ShiftItem[];
    members: { id: number; name: string }[];
}

export const PHASE_LABELS: Record<NonNullable<ShiftRota['phase']>, string> = { build: '設営', event: '本番', strike: '撤収' };

export const STATUS_LABELS: Record<ShiftStatus, string> = {
    pending: '申し込み中',
    confirmed: '確定',
    declined: '辞退',
    no_show: '来なかった',
    refused: '断られた',
};

/** 「受付 2/4 人・あと 2 人」。最大が無ければ最少を分母に */
export function countLabel(item: Pick<ShiftItem, 'confirmed' | 'min' | 'max' | 'short'>): string {
    const of = item.max ?? item.min;
    const base = of > 0 ? `受付 ${item.confirmed}/${of} 人` : `受付 ${item.confirmed} 人`;
    return item.short > 0 ? `${base}・あと ${item.short} 人` : base;
}

/** 手を挙げられるか: まだ申し込んでいない・終わっていない・最大に届いていない */
export function canRaise(item: ShiftItem): boolean {
    if (item.mine !== null || item.ended) return false;
    return item.max === null || item.confirmed + item.pending < item.max;
}

/** 取り消せるか: 申し込み中か確定で、まだ終わっていない */
export const canWithdraw = (item: ShiftItem): boolean => !item.ended && (item.mine === 'pending' || item.mine === 'confirmed');

/** 帯の回に当たる当番（枠と予定どおりの開始で引く） */
export function shiftOf(board: ShiftItem[], slotId: number, scheduledAt: string | undefined): ShiftItem | null {
    if (!scheduledAt) return null;
    const at = new Date(scheduledAt).getTime();
    return board.find((b) => b.slotId === slotId && new Date(b.scheduledAt).getTime() === at) ?? null;
}

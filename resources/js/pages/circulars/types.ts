import type { KitMemberRef } from '@/lib/priv8-kit';

/** priv8: 回覧（App\Features\Priv8Circulars\CircularController） */
export interface CircularRow {
    id: number;
    title: string;
    owner: KitMemberRef | null;
    /** null はメンバー全員 */
    group: { id: number; name: string } | null;
    at: string;
    seen: number;
    /** 自分は: 待たれている・見た・相手ではない（回した人、あとから入った人） */
    mine: 'waiting' | 'seen' | null;
}

export type CircularPerson = KitMemberRef & { seenAt: string | null };

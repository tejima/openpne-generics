import type { SlotOccurrence } from './priv8-flow-slots';

const ms = (iso: string) => new Date(iso).getTime();

/**
 * 誰も発言しないまま終わった回を除く（flow-slot-silent、跡を残さない）。サーバーも除いて渡すが、終わった瞬間に消えるよう画面でも見る。
 * complete は、いちばん新しい書き込みまで読み込んであるか。読み込んでいない間は決められないので、サーバーの答えを待つ
 */
export function withoutSilent(occurrences: SlotOccurrence[], now: number, writtenAt: string[], complete: boolean): SlotOccurrence[] {
    return occurrences.filter(
        (o) => o.spoken || !complete || now < ms(o.endsAt) || writtenAt.some((at) => ms(o.startsAt) <= ms(at) && ms(at) < ms(o.endsAt)),
    );
}

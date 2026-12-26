import { Plus, X } from 'lucide-react';
import { KIT_KINDS } from '@/components/priv8-kit-card';
import { KitInsertButton, type KitInsertGroup } from '@/components/compose/priv8-kit-insert';
import type { KitCard } from '@/lib/priv8-kit';
import { eventHours, eventsAhead, type EventThing, type SlotOccurrence, type SlotState, untilLabel, writeUpDraft } from '@/lib/priv8-flow-slots';

/**
 * priv8: イベント（時間の枠の1回）に、チケット・会場のマップ・アンケート・あとの Stock をまとめる（flow-event-things、
 * App\Features\Priv8Flow\SlotThings）。別の画面は作らず、始まる前は上の帯を開いた所、始まったら始まりの線の下、
 * 終わったら締めの中に出す。枠では囲まず、左右の位置は書き込みと揃える。
 */

const LINK = 'flex items-center gap-1 text-dc-soft hover:text-dc-bright hover:underline';

/** 物を 1 行ずつ。絵は書き込みの顔の列、題は本文の列に置く */
export function EventThingRows({ things, onRemove }: { things: EventThing[]; onRemove?: (id: number) => void }) {
    if (things.length === 0) return null;
    return (
        <ul className="py-1" aria-label="このイベントのもの">
            {things.map(({ id, card, canRemove }) => {
                const { icon: Icon, name } = KIT_KINDS[card.kind];
                return (
                    <li key={id} className="group/thing flex items-center hover:bg-dc-row">
                        <a href={card.href} className="flex min-h-11 min-w-0 flex-1 items-center gap-4 py-1 pl-4 text-sm">
                            <span className="flex w-10 shrink-0 justify-center text-dc-muted">
                                <Icon className="size-5" aria-hidden />
                            </span>
                            <span className="min-w-0 flex-1">
                                <span className="block truncate text-dc-bright">{card.title}</span>
                                <span className="block truncate text-xs text-dc-muted">{[name, card.line].filter(Boolean).join(' ・ ')}</span>
                            </span>
                            {card.action && (
                                <span className={`shrink-0 text-xs ${card.action.primary ? 'rounded-full bg-dc-bright px-3 py-1 text-dc-rail' : 'text-dc-muted'}`}>{card.action.label}</span>
                            )}
                        </a>
                        {canRemove && onRemove ? (
                            <button
                                type="button"
                                onClick={() => onRemove(id)}
                                aria-label={`${card.title}をイベントから外す`}
                                title="イベントから外す"
                                className="flex size-9 shrink-0 items-center justify-center text-dc-muted opacity-0 group-hover/thing:opacity-100 hover:text-dc-red focus-visible:opacity-100 pointer-coarse:opacity-60"
                            >
                                <X className="size-4" aria-hidden />
                            </button>
                        ) : (
                            <span className="w-4 shrink-0" />
                        )}
                    </li>
                );
            })}
        </ul>
    );
}

/** 上の帯を開いた所: いまの回と、このさきの回 */
export function EventPanel({
    state,
    now,
    group,
    onAdd,
    onRemove,
}: {
    state: SlotState;
    now: number;
    group: KitInsertGroup;
    onAdd: (o: SlotOccurrence, href: string) => void;
    onRemove: (id: number) => void;
}) {
    return (
        <div role="region" aria-label="これからの予定" className="max-h-[50dvh] shrink-0 overflow-y-auto border-b border-dc-edge bg-dc-side py-2 text-sm">
            {eventsAhead(state.occurrences, state.slots, now).map((o) => {
                const starts = new Date(o.startsAt).getTime();
                return (
                    <section key={`${o.slotId}@${o.scheduledAt ?? o.startsAt}`} className="py-2">
                        <h2 className="flex items-baseline gap-2 px-4">
                            <span className="min-w-0 truncate text-base text-dc-bright">{o.title}の時間</span>
                            <span className="shrink-0 text-xs text-dc-muted">{starts > now ? untilLabel(starts - now) : 'いま'}</span>
                        </h2>
                        <p className="px-4 text-xs text-dc-muted">
                            {eventHours(o)}
                        </p>
                        <EventThingRows things={o.things ?? []} onRemove={onRemove} />
                        {state.canManage ? (
                            <KitInsertButton group={group} name="イベントに足す" onInsert={(href) => onAdd(o, href)} onClosed={() => undefined} className="flex min-h-9 items-center gap-1 pl-18 text-xs text-dc-link hover:underline">
                                <Plus className="size-4" aria-hidden />
                                チケット・マップ・アンケートを足す
                            </KitInsertButton>
                        ) : null}
                    </section>
                );
            })}
        </div>
    );
}

/** 締めの中: まとめた物と、その時間の会話に出た物を、真ん中に静かに並べる */
export function EventEnding({
    occurrence,
    group,
    firstUrl,
    canWriteUp,
    onAdd,
}: {
    occurrence: SlotOccurrence;
    group: KitInsertGroup;
    /** その回の最初の書き込みへの URL */
    firstUrl: string | null;
    canWriteUp: boolean;
    onAdd: (href: string) => void;
}) {
    const cards = [...(occurrence.things ?? []).map((t) => t.card), ...(occurrence.talked ?? [])];
    // あとの Stock を先に
    const ordered = [...cards.filter((c) => c.kind === 'stock'), ...cards.filter((c) => c.kind !== 'stock')];
    if (ordered.length === 0 && !canWriteUp) return null;
    return (
        <div className="mt-4 flex flex-col items-center gap-2 px-4 text-sm">
            {ordered.length > 0 && (
                <ul className="flex max-w-full flex-col items-center gap-2" aria-label="このイベントのもの">
                    {ordered.map((card) => (
                        <li key={card.href} className="max-w-full">
                            <EndingLink card={card} />
                        </li>
                    ))}
                </ul>
            )}
            {canWriteUp && (
                <KitInsertButton group={group} name="まとめを Stock に書く" draft={writeUpDraft(occurrence, firstUrl)} onInsert={onAdd} onClosed={() => undefined} className={LINK}>
                    <Plus className="size-4" aria-hidden />
                    まとめを Stock に書く
                </KitInsertButton>
            )}
        </div>
    );
}

function EndingLink({ card }: { card: KitCard }) {
    const Icon = KIT_KINDS[card.kind].icon;
    return (
        <a href={card.href} className={LINK}>
            <Icon className="size-4 shrink-0" aria-hidden />
            <span className="truncate">{card.title}</span>
            {card.kind !== 'stock' && card.line && <span className="shrink-0 text-xs text-dc-muted">{card.line.split(' ・ ')[0]}</span>}
        </a>
    );
}

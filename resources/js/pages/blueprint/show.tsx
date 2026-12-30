import { Head, Link, router, usePage } from '@inertiajs/react';
import { CheckCircle2, CircleAlert, DraftingCompass, Quote, Sparkles } from 'lucide-react';
import { type ReactNode, useId, useState } from 'react';
import { AppShell } from '@/components/priv8-app-shell';
import { ActionLink } from '@/components/ui/action-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Heading } from '@/components/ui/heading';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';
import { atFirst, eventDay, orphaned, plain, toBuild } from './plan';
import { HomePreview } from './preview';
import type { BlueprintData, BlueprintItem } from './types';

interface Props extends PageProps {
    blueprint: BlueprintData;
}

const SECTIONS: { title: string; kinds: BlueprintItem['kind'][] }[] = [
    { title: '名前と色', kinds: ['name', 'tagline', 'look'] },
    { title: '部屋', kinds: ['group'] },
    { title: '集まり', kinds: ['event'] },
    { title: 'はじめの書き込み', kinds: ['topic'] },
    { title: '長く残すページ', kinds: ['stock'] },
];

/** 見取り図（章 day3）: 紹介文から AI が描いた SNS の形。見本 → 中身（どの文から作ったか）→「この形で建てる」 */
export default function BlueprintShow() {
    const { blueprint } = usePage<Props>().props;
    const { items, groups, missing, built } = blueprint;
    const [chosen, setChosen] = useState<ReadonlySet<number>>(() => atFirst(items));
    const [building, setBuilding] = useState(false);
    const lost = orphaned(items, chosen, groups);
    const next = toBuild(items, chosen, groups);
    const failed = items.some((i) => i.result && !i.result.ok);
    const odd = items.filter((i) => i.odd?.length).length;
    const toggle = (i: number) =>
        setChosen((now) => {
            const set = new Set(now);
            if (!set.delete(i)) {
                set.add(i);
            }

            return set;
        });
    const build = () => router.post(`/blueprint/${blueprint.id}`, { items: next }, { onStart: () => setBuilding(true), onFinish: () => setBuilding(false) });

    return (
        <>
            <Head title={`${blueprint.title} の見取り図`} />
            <Heading variant="display">{built ? `${blueprint.title} ができました` : `${blueprint.title} の見取り図`}</Heading>
            {built ? (
                <div role="status" className="mt-3">
                    <p className="text-sm text-muted-foreground">
                        {failed ? '作れなかったものが、下に出ています。もう一度押すと、残りだけを作ります。' : '下の題を押すと、できたものが開きます。どれも、あとから直せます。'}
                    </p>
                    <ActionLink href="/" size="lg" shape="pill" className="mt-4 w-full">
                        SNS を見る
                    </ActionLink>
                </div>
            ) : (
                <p className="mt-2 text-sm text-muted-foreground">いただいた文章から描きました。まだ何も作っていません。要らないものは外してください。</p>
            )}

            {odd > 0 && (
                <p className="mt-2 flex gap-1.5 text-sm text-destructive">
                    <CircleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                    AI が、文章に無いことを書き足した所が {odd} つあります。下の赤い字の所を確かめてください。
                </p>
            )}

            <div className="mt-5">
                <HomePreview items={items.filter((item, i) => (chosen.has(i) && !lost.has(i)) || item.result?.ok)} fallback={blueprint.title} />
                {!built && <p className="mt-2 text-center text-xs text-muted-foreground">SNS ホームの見本。外すと、ここも変わります</p>}
            </div>

            {SECTIONS.map(({ title, kinds }) => {
                const own = [...items.entries()].filter(([, item]) => kinds.includes(item.kind));

                return (
                    own.length > 0 && (
                        <section key={title} className="mt-7" aria-label={title}>
                            <Heading as="h2" variant="section">
                                {title}
                            </Heading>
                            <ul className="mt-2 divide-y divide-border rounded-xl border border-border bg-card">
                                {own.map(([i, item]) => (
                                    <Row key={i} item={item} on={chosen.has(i) && !lost.has(i)} lost={lost.has(i)} onToggle={() => toggle(i)} />
                                ))}
                            </ul>
                        </section>
                    )
                );
            })}

            {missing.length > 0 && (
                <section className="mt-7" aria-label="文章からは分からなかったこと">
                    <Heading as="h2" variant="section">
                        文章からは分からなかったこと
                    </Heading>
                    <ul className="mt-2 list-disc space-y-1 pl-5 text-sm">
                        {missing.map((m) => (
                            <li key={m}>{m}</li>
                        ))}
                    </ul>
                    <p className="mt-2 text-xs text-muted-foreground">管理人室で伝えると、管理人が足します。</p>
                </section>
            )}

            {next.length > 0 && (
                <div className="sticky bottom-0 -mx-3 mt-6 border-t border-border bg-background/95 px-3 py-3 pb-safe backdrop-blur sm:mx-0 sm:px-0">
                    <Button size="lg" shape="pill" className="w-full" loading={building} onClick={build}>
                        {building ? '建てています…' : built ? `残りを建てる（${next.length}）` : `この形で建てる（${next.length}）`}
                    </Button>
                </div>
            )}
        </>
    );
}

function Row({ item, on, lost, onToggle }: { item: BlueprintItem; on: boolean; lost: boolean; onToggle: () => void }) {
    const id = useId();
    const [open, setOpen] = useState(false);
    const { title, note, body } = words(item);
    const done = item.result?.ok ?? false;
    const long = body !== undefined && (body.length > 60 || body.includes('\n'));

    return (
        <li className={cn('flex gap-3 px-4 py-3', !on && !done && 'opacity-55')}>
            {done ? <CheckCircle2 className="mt-1 size-4 shrink-0 text-primary" aria-label="できました" /> : <Checkbox id={id} className="mt-1" checked={on} disabled={lost} onChange={onToggle} />}
            <div className="min-w-0 flex-1">
                {done && item.result?.url ? (
                    <Link href={item.result.url} className="text-primary hover:underline">
                        {title}
                    </Link>
                ) : (
                    <label htmlFor={done ? undefined : id}>{title}</label>
                )}
                {item.kind === 'look' && <Swatches colors={[item.background, item.text, item.accent]} />}
                {note && <p className="text-sm text-muted-foreground">{note}</p>}
                {body && <p className={cn('mt-0.5 text-sm break-words whitespace-pre-wrap', long && !open && 'line-clamp-2')}>{open ? body : body.replace(/\s*\n\s*/g, ' ')}</p>}
                {long && (
                    <button type="button" className="text-xs text-primary hover:underline" aria-expanded={open} onClick={() => setOpen(!open)}>
                        {open ? 'たたむ' : '全部読む'}
                    </button>
                )}
                {item.from ? (
                    <p className="mt-1 flex gap-1 text-xs text-muted-foreground">
                        <Quote className="mt-0.5 size-3 shrink-0" aria-label="もとの文" />
                        <span className="line-clamp-2 min-w-0">{item.from}</span>
                    </p>
                ) : (
                    <p className="mt-1 flex gap-1 text-xs text-muted-foreground">
                        <Sparkles className="mt-0.5 size-3 shrink-0" aria-hidden />
                        AI の提案（文章に、そのままの文はありません）
                    </p>
                )}
                {item.odd && (
                    <p className="mt-1 flex gap-1 text-xs text-destructive">
                        <CircleAlert className="mt-0.5 size-3 shrink-0" aria-hidden />
                        文章に無い言葉: {item.odd.map((w) => `「${w}」`).join('')}
                    </p>
                )}
                {lost && <p className="mt-1 text-xs text-muted-foreground">書き込む部屋を外したので、作りません。</p>}
                {item.result?.note && (
                    <p className="mt-1 flex gap-1 text-xs">
                        {!item.result.ok && <CircleAlert className="mt-0.5 size-3 shrink-0 text-destructive" aria-hidden />}
                        {item.result.note}
                    </p>
                )}
            </div>
        </li>
    );
}

/** 1 行の題・そえる一言・中身 */
function words(item: BlueprintItem): { title: string; note?: string; body?: string } {
    switch (item.kind) {
        case 'name':
        case 'tagline':
            return { title: item.value, note: item.kind === 'name' ? 'SNS の名前' : 'ひとこと' };
        case 'look':
            return { title: '色', note: item.why };
        case 'group':
            return { title: item.name, note: item.everyone ? '全員が入る部屋' : item.secret ? '入れた人にだけ見える、隠した部屋' : '入りたい人が入る部屋', body: item.description };
        case 'event':
            return { title: item.title, note: [eventDay(item.date, item.time), item.place, item.capacity && `定員 ${item.capacity}人`].filter(Boolean).join(' ・ '), body: item.content };
        case 'topic':
            return { title: item.title, note: `「${item.group}」に`, body: item.content };
        case 'stock':
            return { title: item.title, body: plain(item.content) };
    }
}

function Swatches({ colors }: { colors: string[] }) {
    return (
        <svg viewBox="0 0 92 28" width="92" height="28" className="my-1" aria-hidden>
            {colors.map((color, i) => (
                <circle key={color + String(i)} cx={14 + i * 32} cy="14" r="12" fill={color} stroke="currentColor" strokeOpacity="0.25" />
            ))}
        </svg>
    );
}

function Layout({ children }: { children?: ReactNode }) {
    const { blueprint } = usePage<Props>().props;

    return (
        <AppShell name="見取り図" icon={DraftingCompass} href={`/blueprint/${blueprint.id}`}>
            {children}
        </AppShell>
    );
}

BlueprintShow.layout = () => Layout;

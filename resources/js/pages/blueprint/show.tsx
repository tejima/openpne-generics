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
import { atFirst, currentStep, eventDay, orphaned, plain, STEPS, toBuild } from './plan';
import { HomePreview } from './preview';
import type { BlueprintData, BlueprintItem } from './types';

interface Props extends PageProps {
    blueprint: BlueprintData;
}

/** 見取り図（章 day3）: 紹介文から AI が描いた SNS の形を、何をする所かの紹介を読みながら、1 段ずつ作っていく */
export default function BlueprintShow() {
    const { blueprint } = usePage<Props>().props;
    const { items, groups, missing } = blueprint;
    const [chosen, setChosen] = useState<ReadonlySet<number>>(() => atFirst(items));
    const [sending, setSending] = useState<'yes' | 'no' | null>(null);
    const lost = orphaned(items, chosen, groups);
    const now = currentStep(items);
    const step = STEPS[now];
    const steps = STEPS.filter(({ kinds }) => items.some((item) => kinds.includes(item.kind)));
    const of = (kinds: BlueprintItem['kind'][]) => [...items.entries()].filter(([, item]) => kinds.includes(item.kind));
    const own = step ? of(step.kinds).filter(([, item]) => !item.result?.ok && !item.later) : [];
    const next = toBuild(items, chosen, groups).filter((i) => own.some(([n]) => n === i));
    const odd = own.filter(([, item]) => item.odd?.length).length;
    const later = steps.slice(step ? steps.indexOf(step) + 1 : steps.length);
    const past = steps.filter((s) => s !== step && !later.includes(s));
    const toggle = (i: number) =>
        setChosen((before) => {
            const set = new Set(before);
            if (!set.delete(i)) {
                set.add(i);
            }

            return set;
        });
    const send = (button: 'yes' | 'no', make: number[], put: number[]) =>
        router.post(`/blueprint/${blueprint.id}`, { items: make, later: put }, { onStart: () => setSending(button), onFinish: () => setSending(null) });
    const rest = (make: number[]) => own.map(([i]) => i).filter((i) => !make.includes(i));

    return (
        <>
            <Head title={`${blueprint.title} の見取り図`} />
            <Heading variant="display">{step ? `${blueprint.title} の見取り図` : `${blueprint.title} ができました`}</Heading>
            <p className="mt-2 text-sm text-muted-foreground">
                {step
                    ? 'いただいた文章から描きました。何をする所かをご紹介しながら、一つずつ作っていきます。途中でやめても、続きから始められます。'
                    : 'どれも、あとから直せます。足したいもの、変えたいものは、管理人室で声をかけてください。'}
            </p>

            <div className="mt-5">
                <HomePreview items={items.filter((item, i) => item.result?.ok || (step?.kinds.includes(item.kind) && chosen.has(i) && !lost.has(i) && !item.later))} fallback={blueprint.title} />
            </div>

            {step ? (
                <section className="mt-7" aria-label={step.title}>
                    <p className="text-sm text-muted-foreground">
                        {steps.indexOf(step) + 1} / {steps.length}
                    </p>
                    <Heading as="h2" variant="section">
                        {step.title}
                    </Heading>
                    <p className="mt-2 leading-relaxed">{step.about}</p>
                    {odd > 0 && (
                        <p className="mt-2 flex gap-1.5 text-sm text-destructive">
                            <CircleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                            AI が、文章に無いことを書き足した所があります。赤い字の所を確かめてください。
                        </p>
                    )}
                    <ul className="mt-3 divide-y divide-border rounded-xl border border-border bg-card">
                        {own.map(([i, item]) => (
                            <Row key={i} item={item} on={chosen.has(i) && !lost.has(i)} lost={lost.has(i)} onToggle={() => toggle(i)} />
                        ))}
                    </ul>
                    <div className="mt-4 grid gap-2">
                        <Button size="lg" shape="pill" loading={sending === 'yes'} disabled={next.length === 0 || sending !== null} onClick={() => send('yes', next, rest(next))}>
                            {step.yes}
                        </Button>
                        <Button size="lg" shape="pill" variant="ghost" loading={sending === 'no'} disabled={sending !== null} onClick={() => send('no', [], rest([]))}>
                            {step.no}
                        </Button>
                    </div>
                    {later.length > 0 && <p className="mt-4 text-sm text-muted-foreground">このあと: {later.map((s) => s.title).join(' → ')}</p>}
                </section>
            ) : (
                <ActionLink href="/" size="lg" shape="pill" className="mt-6 w-full">
                    SNS を見る
                </ActionLink>
            )}

            {past.length > 0 && (
                <section className="mt-9" aria-label="ここまでに作ったもの">
                    <Heading as="h2" variant="section">
                        ここまでに作ったもの
                    </Heading>
                    {past.map(({ title, kinds }) => (
                        <ul key={title} aria-label={title} className="mt-2 divide-y divide-border rounded-xl border border-border bg-card">
                            {of(kinds).map(([i, item]) => (
                                <Made key={i} item={item} busy={sending !== null} lost={'group' in item && lost.has(i)} onMake={() => send('yes', [i], [])} />
                            ))}
                        </ul>
                    ))}
                </section>
            )}

            {!step && missing.length > 0 && (
                <section className="mt-9" aria-label="文章からは分からなかったこと">
                    <Heading as="h2" variant="section">
                        文章からは分からなかったこと
                    </Heading>
                    <ul className="mt-2 list-disc space-y-1 pl-5 text-sm">
                        {missing.map((m) => (
                            <li key={m}>{m}</li>
                        ))}
                    </ul>
                    <p className="mt-2 text-sm text-muted-foreground">管理人室で伝えると、管理人が、何を使うとよいかから一緒に考えます。</p>
                </section>
            )}
        </>
    );
}

/** 作ったもの（開ける）と、いまは作らなかったもの（あとから作れる） */
function Made({ item, busy, lost, onMake }: { item: BlueprintItem; busy: boolean; lost: boolean; onMake: () => void }) {
    const { title, note } = words(item);
    if (!item.result?.ok) {
        return (
            <li className="flex items-center gap-3 py-1 pr-2 pl-4 text-muted-foreground">
                <span className="min-w-0 flex-1">{title}</span>
                {!lost && (
                    <Button variant="link" size="sm" className="min-h-11" disabled={busy} aria-label={`${title} を作る`} onClick={onMake}>
                        やっぱり作る
                    </Button>
                )}
            </li>
        );
    }

    return (
        <li className="flex gap-3 px-4 py-3">
            <CheckCircle2 className="mt-1 size-4 shrink-0 text-primary" aria-label="できました" />
            <div className="min-w-0 flex-1">
                {item.result.url ? (
                    <Link href={item.result.url} className="text-primary hover:underline">
                        {title}
                    </Link>
                ) : (
                    title
                )}
                {item.result.note ? <p className="text-sm text-muted-foreground">{item.result.note}</p> : note && <p className="text-sm text-muted-foreground">{note}</p>}
            </div>
        </li>
    );
}

function Row({ item, on, lost, onToggle }: { item: BlueprintItem; on: boolean; lost: boolean; onToggle: () => void }) {
    const id = useId();
    const [open, setOpen] = useState(false);
    const { title, note, body } = words(item);
    const long = body !== undefined && (body.length > 60 || body.includes('\n'));

    return (
        <li className={cn('flex gap-3 px-4 py-3', !on && 'opacity-55')}>
            <Checkbox id={id} className="mt-1" checked={on} disabled={lost} onChange={onToggle} />
            <div className="min-w-0 flex-1">
                <label htmlFor={id}>{title}</label>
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
                {lost && <p className="mt-1 text-xs text-muted-foreground">書き込む部屋を作っていないので、作れません。</p>}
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

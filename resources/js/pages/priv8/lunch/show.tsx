import { Head, Link, router, usePage } from '@inertiajs/react';
import { Dices, Sparkles, UserRound, Utensils } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Avatar } from '@/components/avatar';
import { KitTalk } from '@/components/priv8-kit-talk';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import type { KitMemberRef } from '@/lib/priv8-kit';
import { useDateFormat } from '@/lib/use-date-format';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';
import { LunchSettings, LunchShell, type LunchTimesValue } from '@/components/priv8-lunch';
import { minutesLeft } from './left';

/** null は、名前を出せない人（席は埋まっている） */
type Face = KitMemberRef | null;

interface Props extends PageProps {
    day: {
        id: number;
        date: string;
        open: boolean;
        drawn: boolean;
        closesAt: string;
        joined: boolean;
        canJoin: boolean;
        people: Face[];
        parties: { letter: string; leavesAt: string; mine: boolean; people: Face[] }[];
        fresh: number[];
    } | null;
    call: string;
    close: string;
    remembers: number;
    tries: number;
    /** サイトの管理者だけ */
    times: LunchTimesValue | null;
}

/** ランチランダマイザー（App\Features\Priv8Lunch）: 締め切り前は集まった顔とボタン 1 つ、締め切ったら自分の組と出発の時刻 */
export default function LunchShow() {
    const { day, call, close, remembers, tries, times } = usePage<Props>().props;
    const date = useDateFormat();
    const [now, setNow] = useState(() => Date.now());
    const [sending, setSending] = useState(false);
    const waiting = day !== null && !day.drawn;

    // 締め切りまでは、集まる顔と残り時間を、開いたままの画面に出す
    useEffect(() => {
        if (!waiting) {
            return;
        }
        const timer = window.setInterval(() => {
            setNow(Date.now());
            if (document.visibilityState === 'visible') {
                router.reload({ only: ['day'] });
            }
        }, 10_000);

        return () => window.clearInterval(timer);
    }, [waiting]);

    if (day === null) {
        return (
            <div className="flex flex-col items-center gap-3 py-16 text-center">
                <Head title="ランチランダマイザー" />
                <Utensils className="size-10 text-muted-foreground" aria-hidden />
                <Heading variant="display">次のランチは、平日の {call}</Heading>
                <p className="text-sm text-muted-foreground">「ランチに行く人！」と声をかけます。</p>
                <HowItDraws {...{ close, remembers, tries }} />
                {times && <LunchSettings times={times} />}
            </div>
        );
    }
    const mine = day.parties.find((p) => p.mine);
    const answer = (joining: boolean) => router.post(`/lunch/${day.id}/answer`, { joining }, { preserveScroll: true, onStart: () => setSending(true), onFinish: () => setSending(false) });

    return (
        <>
            <Head title="今日のランチ" />
            {day.drawn ? (
                <>
                    {mine && (
                        <section aria-label="あなたの組" className="rounded-3xl bg-primary px-5 py-7 text-center text-primary-foreground">
                            <p className="text-sm">あなたは {mine.letter} グループ</p>
                            <p className="mt-1 text-4xl">{date.clockTime(mine.leavesAt)} に出発</p>
                            <ul className="mt-5 flex flex-wrap justify-center gap-2">
                                {mine.people.map((person, i) => (
                                    <Person key={person?.id ?? `x${i}`} person={person} big note={person && day.fresh.includes(person.id) ? 'はじめて' : undefined} />
                                ))}
                            </ul>
                        </section>
                    )}
                    <Heading as="h2" variant="section" className="mt-7">
                        {mine ? 'ほかの組' : '今日の組'}
                    </Heading>
                    <ul className="mt-2 space-y-3">
                        {day.parties
                            .filter((p) => !p.mine)
                            .map((p) => (
                                <li key={p.letter} className="rounded-2xl border border-border bg-card p-4">
                                    <p className="flex items-baseline justify-between">
                                        <span>{p.letter} グループ</span>
                                        <span className="text-sm text-muted-foreground">{date.clockTime(p.leavesAt)} に出発</span>
                                    </p>
                                    <ul className="mt-3 flex flex-wrap gap-3">
                                        {p.people.map((person, i) => (
                                            <Person key={person?.id ?? `x${i}`} person={person} />
                                        ))}
                                    </ul>
                                </li>
                            ))}
                    </ul>
                </>
            ) : (
                <section aria-label="今日のランチ" className="rounded-3xl border border-border bg-card px-5 py-7 text-center">
                    <Heading variant="display">ランチに行く人！</Heading>
                    <p className="mt-1 text-sm text-muted-foreground" role="status">
                        {day.open ? `${date.clockTime(day.closesAt)} まで（あと ${minutesLeft(day.closesAt, now)} 分）` : 'くじを引いています…'}
                        {day.people.length > 0 && ` ・ いま ${day.people.length} 人`}
                    </p>
                    {day.people.length > 0 ? (
                        <ul aria-label={`参加する人 ${day.people.length} 人`} className="mt-5 flex flex-wrap justify-center gap-3">
                            {day.people.map((person, i) => (
                                <Person key={person?.id ?? `x${i}`} person={person} />
                            ))}
                        </ul>
                    ) : (
                        <p className="mt-6 text-sm text-muted-foreground">まだだれもいません</p>
                    )}
                    {day.canJoin && (
                        <Button size="lg" shape="pill" variant={day.joined ? 'outline' : 'default'} className="mt-6 w-full" loading={sending} onClick={() => answer(!day.joined)}>
                            {day.joined ? '参加します（押すと取り消し）' : 'ランチ参加！'}
                        </Button>
                    )}
                </section>
            )}
            <HowItDraws {...{ close, remembers, tries }} />
            {times && <LunchSettings times={times} />}
            <KitTalk href={`/lunch/${day.id}`} className="mt-6" />
        </>
    );
}

/** AI の決めたことは、そのまま信じてもらえる。だから、裏で何をしているかを隠さない */
function HowItDraws({ close, remembers, tries }: { close: string; remembers: number; tries: number }) {
    return (
        <details className="mt-6 w-full rounded-2xl border border-border px-4 text-left text-sm">
            <summary className="flex min-h-11 cursor-pointer items-center gap-2">
                <Dices className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                くじの引き方
            </summary>
            <ul className="list-disc space-y-1 pb-4 pl-5 text-muted-foreground">
                <li>{close} に、ランチランダマイザー君が引きます。人は、だれも選べません</li>
                <li>
                    最大 {tries} 回引いて、最近 {remembers} 回のランチでいっしょだった人が、いちばん重ならない組にします
                </li>
                <li>部署や役職は見ません。SNS でブロックしている人どうしは、できるだけ別の組にします</li>
                <li>引き直しはしません</li>
            </ul>
        </details>
    );
}

function Person({ person, big = false, note }: { person: Face; big?: boolean; note?: string }) {
    if (person === null) {
        return (
            <li className="flex w-16 flex-col items-center gap-1 text-xs">
                <span className="flex size-10 items-center justify-center rounded-full bg-muted text-muted-foreground">
                    <UserRound className="size-5" aria-hidden />
                </span>
                もう 1 人
            </li>
        );
    }

    return (
        <li>
            <Link href={`/member/${person.id}`} className={cn('flex flex-col items-center gap-1 rounded-lg text-xs', big ? 'w-18' : 'w-16')}>
                {/* 色の付いた面の上でも、写真の無い人の文字が読めるように */}
                <span className="rounded-full bg-background text-foreground">
                    <Avatar id={person.id} name={person.name} src={person.imageUrl} color={person.avatarColor} isAi={person.isAi} size={big ? 'lg' : 'md'} decorative />
                </span>
                <span className="line-clamp-2 w-full text-center break-words">{person.name}</span>
                {note && (
                    <span className="flex items-center gap-0.5">
                        <Sparkles className="size-3" aria-hidden />
                        {note}
                    </span>
                )}
            </Link>
        </li>
    );
}

LunchShow.layout = () => LunchShell;

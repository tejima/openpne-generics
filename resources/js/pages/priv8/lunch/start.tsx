import { Head, usePage } from '@inertiajs/react';
import { Utensils } from 'lucide-react';
import { LunchShell, LunchTimes, type LunchTimesValue } from '@/components/priv8-lunch';
import { Heading } from '@/components/ui/heading';
import type { PageProps } from '@/types';

/** ランチランダマイザーを始める（サイトの管理者だけ）。押すと「ランチ」の部屋と、声をかける AI ができる */
export default function LunchStart() {
    const { times } = usePage<PageProps & { times: LunchTimesValue }>().props;

    return (
        <div className="mx-auto max-w-sm py-8 text-center">
            <Head title="ランチランダマイザー" />
            <Utensils className="mx-auto size-10 text-primary" aria-hidden />
            <Heading variant="display" className="mt-3">
                今日はだれと食べる？
            </Heading>
            <p className="mt-2 mb-6 text-sm text-muted-foreground">
                平日に、AI の「ランチランダマイザー君」が「ランチに行く人！」と声をかけます。集まった人をくじで 3〜5 人の組に分けて、出発の時刻も決めます。
            </p>
            <LunchTimes times={times} submit="始める" />
            <p className="mt-3 text-xs text-muted-foreground">みんなが入る「ランチ」の部屋ができて、次の声かけの時刻から動きます。</p>
        </div>
    );
}

LunchStart.layout = () => LunchShell;

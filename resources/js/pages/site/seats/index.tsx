import { Head, Link, router, usePage } from '@inertiajs/react';
import { Armchair } from 'lucide-react';
import type { ReactNode } from 'react';
import { AppShell } from '@/components/priv8-app-shell';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import type { PageProps } from '@/types';

interface Props extends PageProps {
    rooms: { id: number; title: string }[];
    groups: { id: number; name: string }[];
}

/** 座席表（App\Site\Seats）: 教室が 2 つ以上あるか、まだ無いときだけ出る */
export default function SeatsIndex() {
    const { rooms, groups } = usePage<Props>().props;

    return (
        <>
            <Head title="座席表" />
            <Heading variant="display">座席表</Heading>
            <p className="mt-1 text-sm text-muted-foreground">卒業のときの名前で席を並べ、来た人が自分の席に座っていきます。</p>
            {rooms.length > 0 && (
                <ul className="mt-5 space-y-2">
                    {rooms.map((room) => (
                        <li key={room.id}>
                            <Link href={`/seats/${room.id}`} className="flex items-center gap-3 rounded-xl border border-border bg-card p-4 hover:bg-accent">
                                <Armchair className="size-5 text-primary" aria-hidden />
                                {room.title}
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
            {groups.length > 0 && (
                <div className="mt-8">
                    <p className="text-sm text-muted-foreground">どのグループの教室にしますか。見られるのは、そのグループの人だけです。</p>
                    <ul className="mt-3 flex flex-wrap gap-2">
                        {groups.map((group) => (
                            <li key={group.id}>
                                <Button variant="outline" shape="pill" onClick={() => router.post('/seats', { group: group.id })}>
                                    {group.name}
                                </Button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {rooms.length === 0 && groups.length === 0 && <p className="mt-6 text-sm">まだ教室がありません。</p>}
        </>
    );
}

function Layout({ children }: { children?: ReactNode }) {
    return (
        <AppShell name="座席表" icon={Armchair} href="/seats">
            {children}
        </AppShell>
    );
}

SeatsIndex.layout = () => Layout;

import { useForm, usePage } from '@inertiajs/react';
import { Settings2, Utensils } from 'lucide-react';
import type { ReactNode } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { AppShell } from '@/components/priv8-app-shell';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import type { PageProps } from '@/types';

/** ランチランダマイザー（App\Features\Priv8Lunch）の、始める画面と当日の画面が分け合うもの */

export interface LunchTimesValue {
    call: string;
    close: string;
    first: string;
}

export function LunchShell({ children }: { children?: ReactNode }) {
    const { flash } = usePage<PageProps>().props;

    return (
        <AppShell name="ランチランダマイザー" icon={Utensils} href="/lunch">
            {flash.status && (
                <p role="status" className="mb-4 rounded-2xl bg-muted px-4 py-3 text-sm">
                    {flash.status}
                </p>
            )}
            {children}
        </AppShell>
    );
}

/** 声をかける・締め切る・出発の 3 つの時刻。始めるときも、あとで変えるときも同じ */
export function LunchTimes({ times, submit }: { times: LunchTimesValue; submit: string }) {
    const form = useForm({ ...times });
    const error = (form.errors as Record<string, string | undefined>).times;
    const fields: [keyof LunchTimesValue, string][] = [
        ['call', '声をかける'],
        ['close', '締め切ってくじを引く'],
        ['first', '最初の組が出発'],
    ];

    return (
        <form
            className="text-left"
            onSubmit={(e) => {
                e.preventDefault();
                form.post('/lunch/settings', { preserveScroll: true });
            }}
        >
            <div className="space-y-3">
                {fields.map(([key, label]) => (
                    <Field key={key} label={label}>
                        <Input type="time" required value={form.data[key]} onChange={(e) => form.setData(key, e.target.value)} />
                    </Field>
                ))}
            </div>
            {error && (
                <p role="alert" className="mt-3 text-sm text-destructive">
                    {error}
                </p>
            )}
            <Button type="submit" size="lg" shape="pill" className="mt-5 w-full" loading={form.processing}>
                {submit}
            </Button>
        </form>
    );
}

/** 時刻を変える・やめる。サイトの管理者にだけ出す */
export function LunchSettings({ times }: { times: LunchTimesValue }) {
    const confirm = useConfirm();
    const form = useForm({});

    return (
        <details className="mt-3 w-full rounded-2xl border border-border px-4 text-left text-sm">
            <summary className="flex min-h-11 cursor-pointer items-center gap-2">
                <Settings2 className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                時刻を変える・やめる
            </summary>
            <div className="pb-4">
                <LunchTimes times={times} submit="この時刻にする" />
                <Button
                    variant="ghost"
                    shape="pill"
                    className="mt-2 w-full"
                    loading={form.processing}
                    onClick={async () => {
                        if (await confirm({ title: 'ランチの声かけを止めますか？', description: '部屋と、これまでの書き込みは残ります。またいつでも始められます。', confirmLabel: '止める' })) {
                            form.post('/lunch/stop');
                        }
                    }}
                >
                    声かけを止める
                </Button>
            </div>
        </details>
    );
}

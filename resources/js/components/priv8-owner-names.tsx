import { useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { PageProps } from '@/types';

/** priv8: 最初のトピックで、管理人の「何と呼びましょう？」に押して答える（owner-name）。聞かれているオーナーにだけ出る */
export function Priv8OwnerNames() {
    const names = usePage<PageProps & { priv8OwnerNames?: string[] | null }>().props.priv8OwnerNames;
    const [own, setOwn] = useState(false);
    const form = useForm({ name: '' });
    if (!names) {
        return null;
    }
    const send = (name: string) => {
        form.transform(() => ({ name }));
        form.post('/priv8/manager/owner-name', {
            preserveScroll: true,
            onSuccess: () => window.scrollTo({ top: document.documentElement.scrollHeight, behavior: 'smooth' }), // 管理人の返事と、書く欄は下に出る
        });
    };

    return (
        <div role="group" aria-label="呼び名を選ぶ" className="mt-3 space-y-2">
            <div className="flex flex-wrap gap-2">
                {names.map((name) => (
                    <Button key={name} type="button" variant="outline" disabled={form.processing} onClick={() => send(name)}>
                        {name}
                    </Button>
                ))}
                <Button type="button" variant="outline" aria-expanded={own} disabled={form.processing} onClick={() => setOwn(!own)}>
                    自分で決める
                </Button>
            </div>
            {own && (
                <form
                    className="flex gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        send(form.data.name);
                    }}
                >
                    <Input autoFocus required aria-label="呼び名" placeholder="呼び名を書く" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                    <Button type="submit" disabled={form.processing || form.data.name.trim() === ''}>
                        決める
                    </Button>
                </form>
            )}
            {form.errors.name && (
                <p role="alert" className="text-sm text-destructive">
                    {form.errors.name}
                </p>
            )}
        </div>
    );
}

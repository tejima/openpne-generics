import { useForm } from '@inertiajs/react';
import { ImagePlus } from 'lucide-react';
import { type FormEvent, useEffect, useMemo } from 'react';
import { useShrunkPick } from '@/components/images-field';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { RadioPill } from '@/components/ui/radio-pill';
import { Select } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';

export type Audience = 'members' | 'friends' | 'group' | 'private';

interface Values {
    title: string;
    description: string;
    audience: Audience;
    groupId: number | null;
}

/** 出す・直す。写真を先に置く（並べたときの顔になるため） */
export function ItemForm({ action, initial, photoUrl, groups, submit }: { action: string; initial: Values; photoUrl: string | null; groups: { id: number; name: string }[]; submit: string }) {
    const form = useForm<Values & { photo: File | null }>({ ...initial, photo: null });
    const photo = useShrunkPick(form.data.photo, (file) => form.setData('photo', file));
    const picked = useMemo(() => (form.data.photo ? URL.createObjectURL(form.data.photo) : null), [form.data.photo]);
    useEffect(() => () => (picked ? URL.revokeObjectURL(picked) : undefined), [picked]);
    const shown = picked ?? photoUrl;

    // 直し始めた欄のエラーは、送り直すのを待たずに消す
    const write = (field: 'title' | 'description', value: string) => {
        form.setData(field, value);
        form.clearErrors(field);
    };
    const send = (event: FormEvent) => {
        event.preventDefault();
        form.post(action);
    };

    return (
        <form onSubmit={send} className="flex flex-col gap-4">
            <label className="relative flex aspect-4/3 cursor-pointer flex-col items-center justify-center gap-2 overflow-hidden rounded-xl border border-dashed border-input bg-muted text-sm text-muted-foreground has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring">
                {shown ? <img src={shown} alt="" className="absolute inset-0 size-full object-cover" /> : <ImagePlus className="size-7" aria-hidden />}
                <span className={shown ? 'absolute right-2 bottom-2 rounded-full bg-background/90 px-3 py-1 text-xs text-foreground' : ''}>{shown ? '写真を替える' : '写真をのせる'}</span>
                <input type="file" accept={photo.accept} onChange={photo.pick} className="sr-only" />
            </label>
            {(form.errors.photo ?? photo.note) && <p className="text-sm text-destructive">{form.errors.photo ?? photo.note}</p>}
            <Field label="何を貸せますか" error={form.errors.title} required>
                <Input value={form.data.title} maxLength={100} placeholder="例: 4 人用のテント" onChange={(e) => write('title', e.target.value)} />
            </Field>
            <Field label="ひとこと" error={form.errors.description}>
                <Textarea value={form.data.description} maxLength={2000} rows={3} placeholder="状態、受け渡しの場所、いつまでなど" onChange={(e) => write('description', e.target.value)} />
            </Field>
            <fieldset>
                <legend className="mb-2 text-sm">だれに見せますか</legend>
                <div className="flex flex-wrap gap-2">
                    {(
                        [
                            ['members', 'メンバー全員'],
                            ['friends', 'フレンドだけ'],
                            ['group', 'グループだけ'],
                            ['private', '自分だけ'],
                        ] as const
                    ).map(
                        ([value, label]) =>
                            (value !== 'group' || groups.length > 0) &&
                            // 「自分だけ」は、オーナーに渡す見本に使う。ふだんは選ばせず、見本を直すときにだけ出す
                            (value !== 'private' || initial.audience === 'private') && (
                                <RadioPill key={value} name="audience" label={label} checked={form.data.audience === value} onChange={() => form.setData((d) => ({ ...d, audience: value, groupId: value === 'group' ? (d.groupId ?? groups[0]?.id ?? null) : null }))} />
                            ),
                    )}
                </div>
                {form.data.audience === 'group' && (
                    <Select aria-label="グループ" className="mt-2" value={form.data.groupId ?? ''} onChange={(e) => form.setData('groupId', Number(e.target.value))}>
                        {groups.map((g) => (
                            <option key={g.id} value={g.id}>
                                {g.name}
                            </option>
                        ))}
                    </Select>
                )}
                {form.errors.groupId && <p className="mt-1 text-sm text-destructive">{form.errors.groupId}</p>}
            </fieldset>
            <Button type="submit" shape="pill" loading={form.processing || photo.busy}>
                {submit}
            </Button>
        </form>
    );
}

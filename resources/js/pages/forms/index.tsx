import { Head, Link, router, usePage } from "@inertiajs/react";
import { CheckCircle2, ClipboardList, Plus, Users, X } from "lucide-react";
import { useState } from "react";
import { Avatar } from "@/components/avatar";
import { FormsShell } from "@/components/priv8-forms-shell";
import { Timestamp } from "@/components/timestamp";
import { Heading } from "@/components/ui/heading";
import { Button } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import { StatusBadge } from "./status-badge";
import type { FormRow, FormsIndexProps } from "./types";
import { UNTITLED_FORM } from "./types";

/** priv8: アンケートの一覧（/forms）。自分あての受付中のもの、自分が作ったもの。 */
export default function FormsIndex() {
    const { mine, addressed, filter } = usePage<FormsIndexProps>().props;
    const [creating, setCreating] = useState(false);
    const open = addressed.filter((f) => f.status === "open");
    const closed = addressed.filter((f) => f.status !== "open");

    const create = () => {
        setCreating(true);
        router.post(
            "/forms/create",
            { groupId: filter?.id ?? null },
            { onFinish: () => setCreating(false) },
        );
    };

    return (
        <>
            <Head title="Form" />
            <div className="mb-6 flex flex-wrap items-center gap-3">
                <div className="min-w-0 flex-1">
                    <Heading variant="display">Form</Heading>
                    <p className="text-sm text-muted-foreground">
                        質問を並べて、みんなの答えを集める
                    </p>
                </div>
                <Button onClick={create} loading={creating} shape="pill">
                    <Plus className="size-4" aria-hidden />
                    新しいアンケート
                </Button>
            </div>
            {filter && (
                <p className="mb-4 flex items-center gap-2 text-sm">
                    <span className="inline-flex items-center gap-1 rounded-full bg-accent px-3 py-1">
                        <Users className="size-3.5" aria-hidden />
                        {filter.name} のアンケート
                        <Link
                            href="/forms"
                            aria-label="絞り込みを外す"
                            className="ml-1 rounded-full hover:bg-background"
                        >
                            <X className="size-3.5" aria-hidden />
                        </Link>
                    </span>
                </p>
            )}

            <Section
                title="答えられるアンケート"
                empty="いま受け付けているアンケートはありません"
            >
                {open.map((f) => (
                    <Row
                        key={f.id}
                        form={f}
                        href={`/forms/${f.id}`}
                        note={f.answered ? "回答済み" : "未回答"}
                        done={f.answered}
                        owner={f.owner}
                    />
                ))}
            </Section>

            <Section
                title="自分が作ったアンケート"
                empty="まだ作っていません。「新しいアンケート」から作れます"
            >
                {mine.map((f) => (
                    <Row
                        key={f.id}
                        form={f}
                        href={`/forms/${f.id}/edit`}
                        note={`回答 ${f.responseCount}件`}
                    />
                ))}
            </Section>

            {closed.length > 0 && (
                <Section title="締め切ったアンケート" empty="">
                    {closed.map((f) => (
                        <Row
                            key={f.id}
                            form={f}
                            href={`/forms/${f.id}`}
                            note={f.answered ? "回答済み" : "未回答"}
                            done={f.answered}
                            owner={f.owner}
                        />
                    ))}
                </Section>
            )}
        </>
    );
}

FormsIndex.layout = () => FormsShell;

function Section({
    title,
    empty,
    children,
}: {
    title: string;
    empty: string;
    children: React.ReactNode[];
}) {
    return (
        <section className="mb-8">
            <Heading as="h2" variant="label" className="mb-2">
                {title}
            </Heading>
            {children.length === 0 ? (
                <p className="rounded-xl border border-dashed border-border px-4 py-6 text-center text-sm text-muted-foreground">
                    {empty}
                </p>
            ) : (
                <ul className="overflow-hidden rounded-xl border border-border bg-card shadow-sm">
                    {children}
                </ul>
            )}
        </section>
    );
}

function Row({
    form,
    href,
    note,
    done,
    owner,
}: {
    form: FormRow;
    href: string;
    note: string;
    done?: boolean;
    owner?: FormsIndexProps["addressed"][number]["owner"];
}) {
    return (
        <li className="border-b border-border last:border-b-0">
            <Link
                href={href}
                className="flex min-h-14 items-center gap-3 px-4 py-3 hover:bg-accent/60"
            >
                {owner ? (
                    <Avatar
                        id={owner.id}
                        name={owner.name}
                        src={owner.imageUrl}
                        color={owner.avatarColor}
                        isAi={owner.isAi}
                        size="sm"
                        decorative
                    />
                ) : (
                    <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-accent text-primary">
                        <ClipboardList className="size-4" aria-hidden />
                    </span>
                )}
                <span className="min-w-0 flex-1">
                    <span
                        className={cn(
                            "block truncate",
                            form.title === "" && "text-muted-foreground",
                        )}
                    >
                        {form.title || UNTITLED_FORM}
                    </span>
                    <span className="flex flex-wrap items-center gap-x-1.5 text-xs text-muted-foreground">
                        <span>
                            {form.scope === "group"
                                ? (form.group?.name ?? "グループ")
                                : "メンバー全員"}
                        </span>
                        {owner && <span>・ {owner.name}</span>}
                        {form.closesAt && form.status === "open" && (
                            <span>
                                ・ 締め切り{" "}
                                <Timestamp
                                    at={form.closesAt}
                                    preset="listStamp"
                                />
                            </span>
                        )}
                        {!form.closesAt && form.updatedAt && (
                            <span>
                                ・{" "}
                                <Timestamp
                                    at={form.updatedAt}
                                    preset="relative"
                                />
                            </span>
                        )}
                    </span>
                </span>
                <span
                    className={cn(
                        "flex shrink-0 items-center gap-1 text-xs",
                        done ? "text-primary" : "text-muted-foreground",
                    )}
                >
                    {done && <CheckCircle2 className="size-4" aria-hidden />}
                    {note}
                </span>
                <StatusBadge status={form.status} />
            </Link>
        </li>
    );
}

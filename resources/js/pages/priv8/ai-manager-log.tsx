import { Head, Link, usePage } from "@inertiajs/react";
import { Heading } from "@/components/ui/heading";
import { Panel } from "@/components/ui/surface";
import type { PageProps } from "@/types";

/**
 * priv8: AI 管理人がコマンドで行ったグループの操作の記録（App\Features\Priv8AiManager\OperationLogController）。
 * 新しい順に、いつ・誰の頼みで・誰の OK で・何をして・どうなったかを並べる。サイト管理者と AI アカウントの持ち主だけが見る。
 */
interface Person {
    id: number;
    name: string;
}

interface Operation {
    id: number;
    at: string | null;
    operation: string;
    group: Person | null;
    groupName: string;
    target: Person | null;
    requester: Person | null;
    approver: Person | null;
    actor: string;
    via: string | null;
    outcome: "done" | "unchanged" | "refused";
    message: string;
}

interface LogProps extends PageProps {
    operations: Operation[];
    page: { current: number; last: number; total: number };
}

const OPERATION: Record<string, string> = {
    create: "作る",
    add: "入れる",
    remove: "外す",
    role: "役割",
    approve: "申請の承認",
    decline: "申請のお断り",
    update: "変更",
    slot: "時間の枠",
    make: "作る",
};

const OUTCOME: Record<
    Operation["outcome"],
    { label: string; className: string }
> = {
    done: {
        label: "した",
        className: "bg-success/10 text-success",
    },
    unchanged: {
        label: "そのまま",
        className: "bg-muted text-muted-foreground",
    },
    refused: {
        label: "できなかった",
        className: "bg-warning/10 text-warning",
    },
};

/** 「12/23 18:20」の形（その端末の時刻で） */
export function shortTime(iso: string | null): string {
    if (iso === null) {
        return "";
    }
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) {
        return "";
    }
    const pad = (n: number) => String(n).padStart(2, "0");
    return `${d.getMonth() + 1}/${d.getDate()} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

function PersonLink({ person }: { person: Person | null }) {
    return person === null ? null : (
        <Link
            href={`/member/${person.id}`}
            className="text-link hover:underline"
        >
            {person.name}
        </Link>
    );
}

export default function AiManagerLog() {
    const { operations, page } = usePage<LogProps>().props;
    const title = "AI 管理人の操作の記録";

    return (
        <>
            <Head title={title} />
            <Heading variant="page">{title}</Heading>

            <Panel bodyClassName="space-y-3">
                <p className="text-sm text-muted-foreground">
                    コミュニティ管理人（AI）が、頼まれてグループに行ったことを新しい順に並べています（全
                    {page.total}件）。
                </p>

                {operations.length === 0 ? (
                    <p className="text-foreground">まだ記録はありません。</p>
                ) : (
                    <ul className="divide-y">
                        {operations.map((op) => (
                            <li key={op.id} className="space-y-1 py-3">
                                <div className="flex flex-wrap items-center gap-2 text-sm">
                                    <span className="text-muted-foreground tabular-nums">
                                        {shortTime(op.at)}
                                    </span>
                                    <span
                                        className={`rounded px-1.5 py-0.5 text-xs ${OUTCOME[op.outcome].className}`}
                                    >
                                        {OUTCOME[op.outcome].label}
                                    </span>
                                    <span>
                                        {OPERATION[op.operation] ??
                                            op.operation}
                                    </span>
                                    {op.group !== null ? (
                                        <Link
                                            href={`/groups/${op.group.id}`}
                                            className="text-link hover:underline"
                                        >
                                            {op.group.name}
                                        </Link>
                                    ) : (
                                        <span>{op.groupName}</span>
                                    )}
                                </div>
                                <p className="text-foreground">{op.message}</p>
                                <p className="text-xs text-muted-foreground">
                                    {op.requester !== null && (
                                        <>
                                            頼んだ人:{" "}
                                            <PersonLink person={op.requester} />
                                        </>
                                    )}
                                    {op.approver !== null && (
                                        <>
                                            {" "}
                                            ・ OK:{" "}
                                            <PersonLink person={op.approver} />
                                        </>
                                    )}{" "}
                                    ・{" "}
                                    {op.actor === "ai-manager"
                                        ? "AI 管理人"
                                        : op.actor}
                                    {op.via !== null && <> ・ {op.via}</>}
                                </p>
                            </li>
                        ))}
                    </ul>
                )}

                {page.last > 1 && (
                    <div className="flex items-center gap-4 text-sm">
                        {page.current > 1 && (
                            <Link
                                href={`/priv8/ai-manager/log?page=${page.current - 1}`}
                                className="text-link hover:underline"
                            >
                                新しい記録へ
                            </Link>
                        )}
                        <span className="text-muted-foreground">
                            {page.current} / {page.last}
                        </span>
                        {page.current < page.last && (
                            <Link
                                href={`/priv8/ai-manager/log?page=${page.current + 1}`}
                                className="text-link hover:underline"
                            >
                                古い記録へ
                            </Link>
                        )}
                    </div>
                )}
            </Panel>
        </>
    );
}

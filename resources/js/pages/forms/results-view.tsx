import { Download, Trash2 } from "lucide-react";
import { useCallback, useEffect, useState, type CSSProperties } from "react";
import { Avatar } from "@/components/avatar";
import { useConfirm } from "@/components/confirm-dialog";
import { FormCard } from "@/components/priv8-forms-shell";
import { Timestamp } from "@/components/timestamp";
import { xsrfHeader } from "@/lib/csrf";
import { Heading } from "@/components/ui/heading";
import { cn } from "@/lib/utils";
import { answerText } from "./questions";
import type { Question, Results, SummaryRow } from "./types";

/** priv8: 回答の集計（と、作った人には一人ずつの回答・CSV）。開くたびに読み直す。 */
export function ResultsView({
    formId,
    questions,
    anonymous = false,
    onCount,
}: {
    formId: number;
    questions: Question[];
    anonymous?: boolean;
    onCount?: (n: number) => void;
}) {
    const confirm = useConfirm();
    const [results, setResults] = useState<Results | null>(null);
    const [failed, setFailed] = useState(false);
    const [mode, setMode] = useState<"summary" | "individual">("summary");
    const [index, setIndex] = useState(0);

    const load = useCallback(async () => {
        try {
            const res = await fetch(`/forms/${formId}/results`, {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
            });
            if (!res.ok) {
                throw new Error(String(res.status));
            }
            const body = (await res.json()) as Results;
            setResults(body);
            onCount?.(body.total);
        } catch {
            setFailed(true);
        }
    }, [formId, onCount]);

    useEffect(() => {
        void load();
    }, [load]);

    if (failed) {
        return (
            <p className="py-10 text-center text-sm text-muted-foreground">
                集計を読み込めませんでした
            </p>
        );
    }
    if (results === null) {
        return (
            <p className="py-10 text-center text-sm text-muted-foreground">
                読み込んでいます…
            </p>
        );
    }

    const owner = results.responses !== null;
    const one =
        results.responses?.[
            Math.min(index, (results.responses?.length ?? 1) - 1)
        ];
    const remove = async (id: number) => {
        const ok = await confirm({
            title: "この回答を削除しますか？",
            description: "元には戻せません。",
            confirmLabel: "削除",
            danger: true,
        });
        if (!ok) {
            return;
        }
        await fetch(`/forms/${formId}/responses/${id}/delete`, {
            method: "POST",
            headers: { ...xsrfHeader(), Accept: "application/json" },
            credentials: "same-origin",
        });
        await load();
    };

    return (
        <div className="flex flex-col gap-4">
            <FormCard className="flex flex-wrap items-center gap-3">
                <Heading as="h2" variant="page" className="flex-1">
                    回答 {results.total}件
                </Heading>
                {owner && results.total > 0 && (
                    <>
                        <div className="flex rounded-full bg-muted p-0.5 text-sm">
                            {(["summary", "individual"] as const).map((m) => (
                                <button
                                    key={m}
                                    type="button"
                                    onClick={() => setMode(m)}
                                    className={cn(
                                        "rounded-full px-3 py-1",
                                        mode === m
                                            ? "bg-card shadow-sm"
                                            : "text-muted-foreground",
                                    )}
                                >
                                    {m === "summary" ? "概要" : "個別"}
                                </button>
                            ))}
                        </div>
                        <a
                            href={`/forms/${formId}/results.csv`}
                            className="inline-flex items-center gap-1 rounded-full border border-border px-3 py-1 text-sm hover:bg-accent"
                        >
                            <Download className="size-4" aria-hidden />
                            CSV
                        </a>
                    </>
                )}
            </FormCard>

            {results.total === 0 ? (
                <p className="py-6 text-center text-sm text-muted-foreground">
                    まだ回答はありません
                </p>
            ) : mode === "summary" || !owner || !one ? (
                results.summary.map((row) => (
                    <SummaryCard key={row.id} row={row} total={results.total} />
                ))
            ) : (
                <>
                    <FormCard className="flex flex-wrap items-center gap-3">
                        <button
                            type="button"
                            disabled={index <= 0}
                            onClick={() => setIndex(index - 1)}
                            className="rounded-full px-3 py-1 text-sm hover:bg-accent disabled:opacity-40"
                        >
                            ‹ 前
                        </button>
                        <span className="text-sm">
                            {one.number} / {results.responses!.length}
                        </span>
                        <button
                            type="button"
                            disabled={index >= results.responses!.length - 1}
                            onClick={() => setIndex(index + 1)}
                            className="rounded-full px-3 py-1 text-sm hover:bg-accent disabled:opacity-40"
                        >
                            次 ›
                        </button>
                        <span className="ml-auto flex min-w-0 items-center gap-2 text-sm">
                            {one.member ? (
                                <>
                                    <Avatar
                                        id={one.member.id}
                                        name={one.member.name}
                                        src={one.member.imageUrl}
                                        color={one.member.avatarColor}
                                        isAi={one.member.isAi}
                                        size="xs"
                                        decorative
                                    />
                                    <span className="truncate">
                                        {one.member.name}
                                    </span>
                                </>
                            ) : (
                                <span className="text-muted-foreground">
                                    {one.proxyName
                                        ? `${one.proxyName}（幹事が記入）`
                                        : anonymous
                                          ? "匿名"
                                          : "退会したメンバー"}
                                </span>
                            )}
                            {one.submittedAt && (
                                <span className="text-xs text-muted-foreground">
                                    <Timestamp
                                        at={one.submittedAt}
                                        preset="listStamp"
                                    />
                                </span>
                            )}
                        </span>
                        <button
                            type="button"
                            onClick={() => void remove(one.id)}
                            aria-label="この回答を削除"
                            className="rounded-full p-1.5 text-muted-foreground hover:bg-accent hover:text-destructive"
                        >
                            <Trash2 className="size-4" aria-hidden />
                        </button>
                    </FormCard>
                    {questions
                        .filter((q) => q.type !== "section")
                        .map((q) => (
                            <FormCard key={q.id}>
                                <Heading
                                    as="h3"
                                    variant="section"
                                    className="mb-2"
                                >
                                    {q.title || "（無題の質問）"}
                                </Heading>
                                <p
                                    className={cn(
                                        "whitespace-pre-wrap break-words",
                                        answerText(
                                            q,
                                            one.answers,
                                            one.other,
                                        ) === "" && "text-muted-foreground",
                                    )}
                                >
                                    {answerText(q, one.answers, one.other) ||
                                        "（回答なし）"}
                                </p>
                            </FormCard>
                        ))}
                </>
            )}
        </div>
    );
}

function SummaryCard({ row, total }: { row: SummaryRow; total: number }) {
    const max = Math.max(
        1,
        ...(row.counts ?? []).map((c) => c.count),
        row.otherCount ?? 0,
    );
    const base = row.type === "checkbox" ? total : Math.max(1, row.answered);
    const bars = [
        ...(row.counts ?? []),
        ...(row.otherCount ? [{ label: "その他", count: row.otherCount }] : []),
    ];

    return (
        <FormCard>
            <Heading as="h3" variant="section">
                {row.title || "（無題の質問）"}
            </Heading>
            <p className="mb-4 text-xs text-muted-foreground">
                回答 {row.answered}件
            </p>
            {row.counts ? (
                <>
                    {row.type === "scale" &&
                        row.average !== null &&
                        row.average !== undefined && (
                            <p className="mb-3 text-sm">平均 {row.average}</p>
                        )}
                    <ul className="flex flex-col gap-2">
                        {bars.map((c) => (
                            <li
                                key={c.label}
                                className="grid grid-cols-[minmax(4rem,10rem)_1fr_auto] items-center gap-3 text-sm"
                            >
                                <span className="truncate" title={c.label}>
                                    {c.label}
                                </span>
                                <span className="h-5 overflow-hidden rounded bg-muted">
                                    <span
                                        className="block h-full w-(--bar) rounded bg-primary transition-all"
                                        style={
                                            {
                                                "--bar": `${(c.count / max) * 100}%`,
                                            } as CSSProperties
                                        }
                                    />
                                </span>
                                <span className="w-20 text-right tabular-nums text-muted-foreground">
                                    {c.count}（
                                    {Math.round((c.count / base) * 100)}%）
                                </span>
                            </li>
                        ))}
                    </ul>
                    {row.type === "scale" && (row.minLabel || row.maxLabel) && (
                        <p className="mt-2 flex justify-between text-xs text-muted-foreground">
                            <span>{row.minLabel}</span>
                            <span>{row.maxLabel}</span>
                        </p>
                    )}
                    {row.others && row.others.length > 0 && (
                        <TextList texts={row.others} label="「その他」の回答" />
                    )}
                </>
            ) : (
                <TextList texts={row.texts ?? []} />
            )}
        </FormCard>
    );
}

function TextList({ texts, label }: { texts: string[]; label?: string }) {
    if (texts.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                まだ回答はありません
            </p>
        );
    }
    return (
        <div className="mt-3">
            {label && (
                <p className="mb-1 text-xs text-muted-foreground">{label}</p>
            )}
            <ul className="flex max-h-80 flex-col gap-1 overflow-y-auto">
                {texts.map((t, i) => (
                    <li
                        key={i}
                        className="whitespace-pre-wrap break-words rounded-md bg-muted px-3 py-2 text-sm"
                    >
                        {t}
                    </li>
                ))}
            </ul>
        </div>
    );
}

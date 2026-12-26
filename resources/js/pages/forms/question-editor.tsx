import {
    ArrowDown,
    ArrowUp,
    Copy,
    GripHorizontal,
    Plus,
    Trash2,
    X,
} from "lucide-react";
import { FormCard } from "@/components/priv8-forms-shell";
import { Heading } from "@/components/ui/heading";
import { Select } from "@/components/ui/select";
import { cn } from "@/lib/utils";
import { AnswerField } from "./answer-field";
import {
    TYPE_LABEL,
    TYPE_ORDER,
    changeType,
    isChoice,
    nextOptionLabel,
} from "./questions";
import type { Question } from "./types";

const fieldLine =
    "w-full border-b border-transparent bg-transparent py-1 outline-none hover:border-input focus:border-primary";

/** priv8: 編集の画面の一つの質問。選んでいる質問だけ開き、ほかは答える画面と同じ見た目で並べる。 */
export function QuestionEditor({
    q,
    active,
    first,
    last,
    onActivate,
    onChange,
    onDuplicate,
    onRemove,
    onMove,
}: {
    q: Question;
    active: boolean;
    first: boolean;
    last: boolean;
    onActivate: () => void;
    onChange: (q: Question) => void;
    onDuplicate: () => void;
    onRemove: () => void;
    onMove: (delta: -1 | 1) => void;
}) {
    const section = q.type === "section";

    if (!active) {
        return (
            <div
                role="button"
                tabIndex={0}
                onClick={onActivate}
                onKeyDown={(e) =>
                    (e.key === "Enter" || e.key === " ") &&
                    (e.preventDefault(), onActivate())
                }
                className="cursor-pointer rounded-xl outline-none focus-visible:ring-2 focus-visible:ring-ring"
            >
                {section ? (
                    <div className="rounded-xl bg-primary px-5 py-4 text-primary-foreground shadow-sm">
                        <p className="text-lg break-words">
                            {q.title || "見出し"}
                        </p>
                        {q.description && (
                            <p className="mt-1 whitespace-pre-wrap break-words text-sm opacity-90">
                                {q.description}
                            </p>
                        )}
                    </div>
                ) : (
                    <FormCard className="hover:border-primary/50">
                        <Heading
                            as="h3"
                            variant="section"
                            className="mb-1 break-words"
                        >
                            {q.title || (
                                <span className="text-muted-foreground">
                                    質問
                                </span>
                            )}
                            {q.required && (
                                <span className="ml-1 text-destructive">*</span>
                            )}
                        </Heading>
                        {q.description && (
                            <p className="mb-2 whitespace-pre-wrap break-words text-sm text-muted-foreground">
                                {q.description}
                            </p>
                        )}
                        <div className="pointer-events-none mt-3 opacity-80">
                            <AnswerField
                                q={q}
                                value={undefined}
                                other=""
                                onChange={() => {}}
                                disabled
                            />
                        </div>
                    </FormCard>
                )}
            </div>
        );
    }

    const set = (patch: Partial<Question>) => onChange({ ...q, ...patch });
    const options = q.options ?? [];
    const setOption = (i: number, label: string) =>
        set({ options: options.map((o, j) => (j === i ? label : o)) });

    return (
        <FormCard
            className="border-l-4 border-l-primary shadow-md"
            aria-label="編集中の質問"
        >
            <div className="mb-1 flex justify-center text-muted-foreground/50">
                <GripHorizontal className="size-4" aria-hidden />
            </div>
            <div className="flex flex-col gap-3 sm:flex-row sm:items-start">
                <input
                    autoFocus
                    value={q.title}
                    maxLength={300}
                    onChange={(e) => set({ title: e.target.value })}
                    placeholder={section ? "見出し" : "質問"}
                    aria-label={section ? "見出し" : "質問"}
                    className="min-w-0 flex-1 rounded-t-md border-b-2 border-input bg-muted/60 px-3 py-3 text-base outline-none focus:border-primary"
                />
                <Select
                    className="sm:w-48"
                    value={q.type}
                    onChange={(e) =>
                        onChange(
                            changeType(q, e.target.value as Question["type"]),
                        )
                    }
                    aria-label="質問の種類"
                >
                    {TYPE_ORDER.map((t) => (
                        <option key={t} value={t}>
                            {TYPE_LABEL[t]}
                        </option>
                    ))}
                </Select>
            </div>
            <textarea
                value={q.description}
                maxLength={2000}
                rows={q.description.includes("\n") ? 3 : 1}
                onChange={(e) => set({ description: e.target.value })}
                placeholder="説明（なくてもよい）"
                aria-label="説明"
                className={cn(fieldLine, "mt-3 resize-y text-sm")}
            />

            <div className="mt-4">
                {isChoice(q.type) && (
                    <ul className="flex flex-col gap-1">
                        {options.map((o, i) => (
                            <li key={i} className="flex items-center gap-3">
                                <Marker type={q.type} index={i} />
                                <input
                                    value={o}
                                    maxLength={200}
                                    onChange={(e) =>
                                        setOption(i, e.target.value)
                                    }
                                    aria-label={`選択肢 ${i + 1}`}
                                    className={cn(fieldLine, "flex-1")}
                                />
                                {options.length > 1 && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            set({
                                                options: options.filter(
                                                    (_, j) => j !== i,
                                                ),
                                            })
                                        }
                                        aria-label={`選択肢 ${i + 1} を削除`}
                                        className="rounded-full p-1.5 text-muted-foreground hover:bg-accent"
                                    >
                                        <X className="size-4" aria-hidden />
                                    </button>
                                )}
                            </li>
                        ))}
                        {q.other && (
                            <li className="flex items-center gap-3 text-muted-foreground">
                                <Marker type={q.type} index={options.length} />
                                <span className="flex-1 border-b border-dotted border-input py-1">
                                    その他…
                                </span>
                                <button
                                    type="button"
                                    onClick={() => set({ other: false })}
                                    aria-label="「その他」を削除"
                                    className="rounded-full p-1.5 hover:bg-accent"
                                >
                                    <X className="size-4" aria-hidden />
                                </button>
                            </li>
                        )}
                        {options.length < 50 && (
                            <li className="flex flex-wrap items-center gap-3 text-sm">
                                <Marker
                                    type={q.type}
                                    index={options.length + (q.other ? 1 : 0)}
                                />
                                <button
                                    type="button"
                                    onClick={() =>
                                        set({
                                            options: [
                                                ...options,
                                                nextOptionLabel(options),
                                            ],
                                        })
                                    }
                                    className="py-1 text-muted-foreground hover:text-foreground"
                                >
                                    選択肢を追加
                                </button>
                                {q.type !== "dropdown" && !q.other && (
                                    <>
                                        <span className="text-muted-foreground">
                                            または
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() => set({ other: true })}
                                            className="py-1 text-primary hover:underline"
                                        >
                                            「その他」を追加
                                        </button>
                                    </>
                                )}
                            </li>
                        )}
                    </ul>
                )}
                {q.type === "scale" && (
                    <div className="flex flex-col gap-3 text-sm">
                        <div className="flex items-center gap-2">
                            <Select
                                size="compact"
                                className="w-auto"
                                value={q.min ?? 1}
                                onChange={(e) =>
                                    set({ min: Number(e.target.value) })
                                }
                                aria-label="目盛りの最小"
                            >
                                <option value={0}>0</option>
                                <option value={1}>1</option>
                            </Select>
                            <span>〜</span>
                            <Select
                                size="compact"
                                className="w-auto"
                                value={q.max ?? 5}
                                onChange={(e) =>
                                    set({ max: Number(e.target.value) })
                                }
                                aria-label="目盛りの最大"
                            >
                                {[2, 3, 4, 5, 6, 7, 8, 9, 10].map((n) => (
                                    <option key={n} value={n}>
                                        {n}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <label className="flex items-center gap-2">
                            <span className="w-6 text-muted-foreground">
                                {q.min ?? 1}
                            </span>
                            <input
                                value={q.minLabel ?? ""}
                                maxLength={50}
                                onChange={(e) =>
                                    set({ minLabel: e.target.value })
                                }
                                placeholder="ラベル（なくてもよい）"
                                className={cn(fieldLine, "max-w-64")}
                            />
                        </label>
                        <label className="flex items-center gap-2">
                            <span className="w-6 text-muted-foreground">
                                {q.max ?? 5}
                            </span>
                            <input
                                value={q.maxLabel ?? ""}
                                maxLength={50}
                                onChange={(e) =>
                                    set({ maxLabel: e.target.value })
                                }
                                placeholder="ラベル（なくてもよい）"
                                className={cn(fieldLine, "max-w-64")}
                            />
                        </label>
                    </div>
                )}
                {(q.type === "short" ||
                    q.type === "paragraph" ||
                    q.type === "date") && (
                    <p className="w-2/3 border-b border-dotted border-input py-1 text-sm text-muted-foreground">
                        {q.type === "short"
                            ? "記述式テキスト（短文回答）"
                            : q.type === "paragraph"
                              ? "記述式テキスト（長文回答）"
                              : "年 / 月 / 日"}
                    </p>
                )}
            </div>

            <div className="mt-5 flex flex-wrap items-center justify-end gap-1 border-t border-border pt-3">
                <IconButton
                    label="上へ"
                    disabled={first}
                    onClick={() => onMove(-1)}
                >
                    <ArrowUp className="size-4" aria-hidden />
                </IconButton>
                <IconButton
                    label="下へ"
                    disabled={last}
                    onClick={() => onMove(1)}
                >
                    <ArrowDown className="size-4" aria-hidden />
                </IconButton>
                <IconButton label="コピーを作る" onClick={onDuplicate}>
                    <Copy className="size-4" aria-hidden />
                </IconButton>
                <IconButton label="削除" onClick={onRemove}>
                    <Trash2 className="size-4" aria-hidden />
                </IconButton>
                {!section && (
                    <label className="ml-2 flex cursor-pointer items-center gap-2 border-l border-border pl-3 text-sm">
                        必須
                        <Toggle
                            checked={q.required}
                            onChange={(v) => set({ required: v })}
                            label="必須"
                        />
                    </label>
                )}
            </div>
        </FormCard>
    );
}

function Marker({ type, index }: { type: Question["type"]; index: number }) {
    if (type === "dropdown") {
        return (
            <span className="w-5 shrink-0 text-right text-sm text-muted-foreground">
                {index + 1}.
            </span>
        );
    }
    return (
        <span
            className={cn(
                "size-4 shrink-0 border-2 border-input",
                type === "choice" ? "rounded-full" : "rounded-sm",
            )}
            aria-hidden
        />
    );
}

function IconButton({
    label,
    disabled,
    onClick,
    children,
}: {
    label: string;
    disabled?: boolean;
    onClick: () => void;
    children: React.ReactNode;
}) {
    return (
        <button
            type="button"
            title={label}
            aria-label={label}
            disabled={disabled}
            onClick={onClick}
            className="rounded-full p-2 text-muted-foreground hover:bg-accent hover:text-foreground disabled:opacity-30"
        >
            {children}
        </button>
    );
}

export function Toggle({
    checked,
    onChange,
    label,
}: {
    checked: boolean;
    onChange: (v: boolean) => void;
    label: string;
}) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            aria-label={label}
            onClick={() => onChange(!checked)}
            className={cn(
                "relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors",
                checked ? "bg-primary" : "bg-input",
            )}
        >
            <span
                className={cn(
                    "inline-block size-4 rounded-full bg-card shadow transition-transform",
                    checked ? "translate-x-4.5" : "translate-x-0.5",
                )}
            />
        </button>
    );
}

/** 質問を足すボタンの列（選んでいる質問のすぐ後ろに足す）。 */
export function AddBar({ onAdd }: { onAdd: (type: Question["type"]) => void }) {
    return (
        <div className="flex flex-wrap justify-center gap-2">
            <button
                type="button"
                onClick={() => onAdd("choice")}
                className="inline-flex items-center gap-1 rounded-full border border-border bg-card px-4 py-2 text-sm shadow-sm hover:bg-accent"
            >
                <Plus className="size-4" aria-hidden />
                質問を追加
            </button>
            <button
                type="button"
                onClick={() => onAdd("section")}
                className="inline-flex items-center gap-1 rounded-full border border-border bg-card px-4 py-2 text-sm shadow-sm hover:bg-accent"
            >
                <Plus className="size-4" aria-hidden />
                見出しを追加
            </button>
        </div>
    );
}

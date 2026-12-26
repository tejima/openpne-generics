import { Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { cn } from "@/lib/utils";
import type { AnswerValue, Question } from "./types";

const OTHER = "__other__";

/** priv8: 一つの質問の答える欄。value・other は親が持つ。 */
export function AnswerField({
    q,
    value,
    other,
    onChange,
    disabled = false,
    invalid = false,
}: {
    q: Question;
    value: AnswerValue | undefined;
    other: string;
    onChange: (value: AnswerValue | undefined, other: string) => void;
    disabled?: boolean;
    invalid?: boolean;
}) {
    const name = `q-${q.id}`;
    const options = q.options ?? [];

    switch (q.type) {
        case "short":
            return (
                <Input
                    value={typeof value === "string" ? value : ""}
                    onChange={(e) => onChange(e.target.value, other)}
                    disabled={disabled}
                    aria-invalid={invalid}
                    aria-labelledby={`${name}-title`}
                    maxLength={500}
                    placeholder="回答を入力"
                />
            );
        case "paragraph":
            return (
                <Textarea
                    value={typeof value === "string" ? value : ""}
                    onChange={(e) => onChange(e.target.value, other)}
                    disabled={disabled}
                    aria-invalid={invalid}
                    aria-labelledby={`${name}-title`}
                    maxLength={5000}
                    rows={4}
                    placeholder="回答を入力"
                />
            );
        case "date":
            return (
                <Input
                    type="date"
                    className="w-auto"
                    value={typeof value === "string" ? value : ""}
                    onChange={(e) => onChange(e.target.value, other)}
                    disabled={disabled}
                    aria-invalid={invalid}
                    aria-labelledby={`${name}-title`}
                />
            );
        case "dropdown":
            return (
                <Select
                    className="w-auto min-w-48"
                    value={typeof value === "string" ? value : ""}
                    onChange={(e) =>
                        onChange(
                            e.target.value === "" ? undefined : e.target.value,
                            other,
                        )
                    }
                    disabled={disabled}
                    aria-invalid={invalid}
                    aria-labelledby={`${name}-title`}
                >
                    <option value="">選択</option>
                    {options.map((o) => (
                        <option key={o} value={o}>
                            {o}
                        </option>
                    ))}
                </Select>
            );
        case "choice": {
            const picked =
                typeof value === "string" ? value : other !== "" ? OTHER : "";
            return (
                <div
                    role="radiogroup"
                    aria-labelledby={`${name}-title`}
                    className="flex flex-col gap-1"
                >
                    {options.map((o) => (
                        <Choice
                            key={o}
                            type="radio"
                            name={name}
                            checked={picked === o}
                            disabled={disabled}
                            label={o}
                            onChange={() => onChange(o, "")}
                        />
                    ))}
                    {q.other && (
                        <OtherChoice
                            type="radio"
                            name={name}
                            checked={picked === OTHER}
                            disabled={disabled}
                            text={other}
                            onCheck={() => onChange(OTHER, other)}
                            onText={(t) => onChange(OTHER, t)}
                        />
                    )}
                    {picked !== "" && !q.required && !disabled && (
                        <button
                            type="button"
                            onClick={() => onChange(undefined, "")}
                            className="self-end text-xs text-muted-foreground hover:text-foreground hover:underline"
                        >
                            選択を解除
                        </button>
                    )}
                </div>
            );
        }
        case "checkbox": {
            const list = Array.isArray(value) ? value : [];
            const otherOn = other !== "" || list.includes(OTHER);
            const toggle = (o: string) =>
                onChange(
                    list.includes(o)
                        ? list.filter((x) => x !== o)
                        : [...list, o],
                    other,
                );
            return (
                <div
                    role="group"
                    aria-labelledby={`${name}-title`}
                    className="flex flex-col gap-1"
                >
                    {options.map((o) => (
                        <Choice
                            key={o}
                            type="checkbox"
                            name={name}
                            checked={list.includes(o)}
                            disabled={disabled}
                            label={o}
                            onChange={() => toggle(o)}
                        />
                    ))}
                    {q.other && (
                        <OtherChoice
                            type="checkbox"
                            name={name}
                            checked={otherOn}
                            disabled={disabled}
                            text={other}
                            onCheck={() =>
                                otherOn
                                    ? onChange(
                                          list.filter((x) => x !== OTHER),
                                          "",
                                      )
                                    : onChange([...list, OTHER], other)
                            }
                            onText={(t) =>
                                onChange(
                                    list.includes(OTHER)
                                        ? list
                                        : [...list, OTHER],
                                    t,
                                )
                            }
                        />
                    )}
                </div>
            );
        }
        case "scale": {
            const min = q.min ?? 1;
            const max = q.max ?? 5;
            const steps = Array.from(
                { length: max - min + 1 },
                (_, i) => min + i,
            );
            return (
                <div
                    role="radiogroup"
                    aria-labelledby={`${name}-title`}
                    className="flex items-end gap-2 overflow-x-auto pb-1"
                >
                    {q.minLabel && (
                        <span className="shrink-0 pb-2 text-xs text-muted-foreground">
                            {q.minLabel}
                        </span>
                    )}
                    {steps.map((n) => (
                        <label
                            key={n}
                            className="flex min-w-9 shrink-0 cursor-pointer flex-col items-center gap-1 text-sm"
                        >
                            <span>{n}</span>
                            <input
                                type="radio"
                                name={name}
                                className="size-5 accent-primary"
                                checked={value === n}
                                disabled={disabled}
                                onChange={() => onChange(n, other)}
                            />
                        </label>
                    ))}
                    {q.maxLabel && (
                        <span className="shrink-0 pb-2 text-xs text-muted-foreground">
                            {q.maxLabel}
                        </span>
                    )}
                </div>
            );
        }
        default:
            return null;
    }
}

function Choice({
    type,
    name,
    checked,
    disabled,
    label,
    onChange,
}: {
    type: "radio" | "checkbox";
    name: string;
    checked: boolean;
    disabled: boolean;
    label: string;
    onChange: () => void;
}) {
    return (
        <label
            className={cn(
                "flex min-h-10 cursor-pointer items-center gap-3 rounded-md px-2",
                !disabled && "hover:bg-accent/60",
            )}
        >
            <input
                type={type}
                name={name}
                className="size-5 shrink-0 accent-primary"
                checked={checked}
                disabled={disabled}
                onChange={onChange}
            />
            <span className="min-w-0 break-words">{label}</span>
        </label>
    );
}

function OtherChoice({
    type,
    name,
    checked,
    disabled,
    text,
    onCheck,
    onText,
}: {
    type: "radio" | "checkbox";
    name: string;
    checked: boolean;
    disabled: boolean;
    text: string;
    onCheck: () => void;
    onText: (t: string) => void;
}) {
    return (
        <div className="flex min-h-10 items-center gap-3 px-2">
            <input
                type={type}
                name={name}
                aria-label="その他"
                className="size-5 shrink-0 accent-primary"
                checked={checked}
                disabled={disabled}
                onChange={onCheck}
            />
            <span className="shrink-0">その他:</span>
            <input
                type="text"
                value={text}
                disabled={disabled}
                maxLength={500}
                onChange={(e) => onText(e.target.value)}
                aria-label="その他の回答"
                className="min-w-0 flex-1 border-b border-input bg-transparent py-1 outline-none focus:border-primary"
            />
        </div>
    );
}

/** 画面の状態から、送る形にする（「その他」の印を外す）。 */
export function toPayload(
    answers: Record<string, AnswerValue>,
): Record<string, AnswerValue> {
    const out: Record<string, AnswerValue> = {};
    for (const [id, v] of Object.entries(answers)) {
        if (v === OTHER) {
            continue;
        }
        out[id] = Array.isArray(v) ? v.filter((x) => x !== OTHER) : v;
    }
    return out;
}

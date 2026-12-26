import type { AnswerValue, Answers, Question, QuestionType } from "./types";

/** priv8: アンケートの質問を並べ替え・作り替える小さな関数（画面から切り離してテストする）。 */

export const TYPE_LABEL: Record<QuestionType, string> = {
    short: "記述式（短文）",
    paragraph: "段落（長文）",
    choice: "ラジオボタン",
    checkbox: "チェックボックス",
    dropdown: "プルダウン",
    scale: "均等目盛り",
    date: "日付",
    section: "見出し",
};

export const TYPE_ORDER: QuestionType[] = [
    "short",
    "paragraph",
    "choice",
    "checkbox",
    "dropdown",
    "scale",
    "date",
    "section",
];

const CHOICE_TYPES: QuestionType[] = ["choice", "checkbox", "dropdown"];

export function isChoice(type: QuestionType): boolean {
    return CHOICE_TYPES.includes(type);
}

export function newId(): string {
    return Math.random().toString(36).slice(2, 10).padEnd(8, "0");
}

export function newQuestion(
    type: QuestionType = "choice",
    id: string = newId(),
): Question {
    return changeType(
        { id, type: "short", title: "", description: "", required: false },
        type,
    );
}

/** 種類を変える。選択肢・目盛りは、移った先で使うものだけ残す（選択肢どうしの移動では選択肢を引き継ぐ）。 */
export function changeType(q: Question, type: QuestionType): Question {
    const base: Question = {
        id: q.id,
        type,
        title: q.title,
        description: q.description,
        required: type === "section" ? false : q.required,
    };
    if (isChoice(type)) {
        const options =
            q.options && q.options.length > 0 ? q.options : ["選択肢 1"];
        return {
            ...base,
            options,
            other: type === "dropdown" ? false : (q.other ?? false),
        };
    }
    if (type === "scale") {
        return {
            ...base,
            min: q.min ?? 1,
            max: q.max ?? 5,
            minLabel: q.minLabel ?? "",
            maxLabel: q.maxLabel ?? "",
        };
    }
    return base;
}

export function move<T>(list: T[], from: number, to: number): T[] {
    if (to < 0 || to >= list.length || from === to) {
        return list;
    }
    const next = [...list];
    next.splice(to, 0, ...next.splice(from, 1));
    return next;
}

export function duplicate(
    list: Question[],
    index: number,
    id: string = newId(),
): Question[] {
    const q = list[index];
    if (!q) {
        return list;
    }
    const copy: Question = {
        ...q,
        id,
        options: q.options ? [...q.options] : undefined,
    };
    return [...list.slice(0, index + 1), copy, ...list.slice(index + 1)];
}

/** 新しい選択肢の名前（「選択肢 n」で、まだ無いもの）。 */
export function nextOptionLabel(options: string[]): string {
    let n = options.length + 1;
    while (options.includes(`選択肢 ${n}`)) {
        n++;
    }
    return `選択肢 ${n}`;
}

function isEmpty(value: AnswerValue | undefined): boolean {
    return (
        value === undefined ||
        value === "" ||
        (Array.isArray(value) && value.length === 0)
    );
}

/** 送る前に、必須の質問で空のものを探す（サーバーでも確かめる）。 */
export function missingRequired(
    questions: Question[],
    answers: Answers,
): string[] {
    return questions
        .filter((q) => q.required && q.type !== "section")
        .filter(
            (q) =>
                isEmpty(answers.answers[q.id]) &&
                (answers.other[q.id] ?? "").trim() === "",
        )
        .map((q) => q.id);
}

/** 一人の回答を一行の文にする（一人ずつの画面で）。 */
export function answerText(
    q: Question,
    answers: Record<string, AnswerValue>,
    other: Record<string, string>,
): string {
    const value = answers[q.id];
    const parts =
        value === undefined
            ? []
            : Array.isArray(value)
              ? value
              : [String(value)];
    const o = other[q.id];
    return [...parts, ...(o ? [`その他: ${o}`] : [])].join("、");
}

/** <input type="datetime-local"> の値と ISO の文字列の行き来。 */
export function toLocalInput(iso: string | null): string {
    if (!iso) {
        return "";
    }
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) {
        return "";
    }
    const pad = (n: number) => String(n).padStart(2, "0");
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

export function fromLocalInput(value: string): string | null {
    if (value === "") {
        return null;
    }
    const d = new Date(value);
    return Number.isNaN(d.getTime()) ? null : d.toISOString();
}

/** 先着の人数の欄に打たれた文。空・0・数でないものは「決めない」 */
export function toLimit(text: string): number | null {
    const n = Math.floor(Number(text));
    return Number.isFinite(n) && n >= 1 ? Math.min(n, 100000) : null;
}

/** 先着の人数に達したか */
export function isFull(limit: number | null, count: number): boolean {
    return limit !== null && count >= limit;
}

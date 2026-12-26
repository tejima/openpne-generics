import { Head, Link, router, usePage } from "@inertiajs/react";
import { Copy, Eye, Link2, MoreHorizontal, Trash2 } from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { useConfirm } from "@/components/confirm-dialog";
import { FormCard, FormsShell } from "@/components/priv8-forms-shell";
import { Heading } from "@/components/ui/heading";
import { Button } from "@/components/ui/button";
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { Select } from "@/components/ui/select";
import { xsrfHeader } from "@/lib/csrf";
import { cn } from "@/lib/utils";
import {
    DocSaver,
    type DocPatch,
    type SaveStatus,
    type SendResult,
} from "./autosave";
import { AddBar, QuestionEditor, Toggle } from "./question-editor";
import {
    duplicate,
    fromLocalInput,
    isFull,
    move,
    newId,
    newQuestion,
    toLimit,
    toLocalInput,
} from "./questions";
import { ResultsView } from "./results-view";
import { StatusBadge } from "./status-badge";
import type {
    EditorForm,
    FormEditProps,
    FormScope,
    FormStatus,
    Question,
} from "./types";
import { UNTITLED_FORM } from "./types";

interface Draft {
    title: string;
    description: string;
    questions: Question[];
    scope: FormScope;
    groupId: number | null;
    anonymous: boolean;
    allowEdit: boolean;
    showSummary: boolean;
    closesAt: string | null;
    thanks: string;
    responseLimit: number | null;
}

const STATUS_TEXT: Record<SaveStatus, string> = {
    saved: "保存しました",
    pending: "編集中…",
    saving: "保存しています…",
    conflict: "ほかの画面で変更されました",
    error: "つながりません。もう一度送ります",
};

function draftOf(form: EditorForm): Draft {
    return {
        title: form.title,
        description: form.description,
        questions: form.questions,
        scope: form.scope,
        groupId: form.groupId,
        anonymous: form.anonymous,
        allowEdit: form.allowEdit,
        showSummary: form.showSummary,
        closesAt: form.closesAt,
        thanks: form.thanks,
        responseLimit: form.responseLimit,
    };
}

/** priv8: アンケートを作る画面（/forms/{id}/edit）。質問・回答・設定の3つのタブ。手を止めると保存する。 */
export default function FormEdit() {
    const {
        form,
        groups,
        responseCount,
        finishOn,
        tab: initialTab,
    } = usePage<FormEditProps>().props;
    const confirm = useConfirm();
    const [draft, setDraft] = useState<Draft>(() => draftOf(form));
    const [tab, setTab] = useState(initialTab);
    const [active, setActive] = useState<string | null>(
        form.questions[0]?.id ?? null,
    );
    const [status, setStatus] = useState<SaveStatus>("saved");
    const [conflict, setConflict] = useState<EditorForm | null>(null);
    const [count, setCount] = useState(responseCount);
    const [copied, setCopied] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const draftRef = useRef(draft);
    draftRef.current = draft;

    const saver = useMemo(
        () =>
            new DocSaver<{ status: FormStatus }, EditorForm>({
                version: form.version,
                send: (patch, version) =>
                    send(form.id, patch, version, setError),
                onStatus: setStatus,
                onConflict: setConflict,
            }),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [],
    );

    // 離れるときは書きかけを送る
    useEffect(() => {
        const offBefore = router.on("before", () => {
            void saver.flush();
        });
        const onUnload = (e: BeforeUnloadEvent) => {
            if (saver.dirty) {
                void saver.flush();
                e.preventDefault();
            }
        };
        window.addEventListener("beforeunload", onUnload);
        return () => {
            offBefore();
            window.removeEventListener("beforeunload", onUnload);
            saver.dispose();
        };
    }, [saver]);

    const update = useCallback(
        (patch: Partial<Draft>) => {
            const next = { ...draftRef.current, ...patch };
            draftRef.current = next;
            setDraft(next);
            setError(null);
            saver.change({ content: JSON.stringify(next) });
        },
        [saver],
    );

    const setQuestions = (fn: (list: Question[]) => Question[]) =>
        update({ questions: fn(draftRef.current.questions) });
    const addQuestion = (type: Question["type"]) => {
        const q = newQuestion(type);
        const at =
            active === null
                ? -1
                : draft.questions.findIndex((x) => x.id === active);
        setQuestions((list) =>
            at === -1
                ? [...list, q]
                : [...list.slice(0, at + 1), q, ...list.slice(at + 1)],
        );
        setActive(q.id);
    };

    const changeStatus = async (next: "open" | "closed") => {
        if (
            next === "open" &&
            draft.closesAt &&
            new Date(draft.closesAt).getTime() <= Date.now()
        ) {
            update({ closesAt: null });
        }
        await saver.flush();
        router.post(
            `/forms/${form.id}/status`,
            { status: next },
            {
                preserveScroll: true,
                preserveState: true,
                onError: (e) => setError(Object.values(e)[0] ?? null),
            },
        );
    };

    const remove = async () => {
        const ok = await confirm({
            title: `「${draft.title || UNTITLED_FORM}」を削除しますか？`,
            description:
                count > 0
                    ? `集まった回答 ${count}件も一緒に消えます。元には戻せません。`
                    : "元には戻せません。",
            confirmLabel: "削除",
            danger: true,
        });
        if (ok) {
            saver.dispose();
            router.post(`/forms/${form.id}/delete`);
        }
    };

    const copyLink = async () => {
        await navigator.clipboard?.writeText(
            `${window.location.origin}/forms/${form.id}`,
        );
        setCopied(true);
        setTimeout(() => setCopied(false), 2000);
    };

    const resolveConflict = (mine: boolean) => {
        if (!conflict) {
            return;
        }
        if (mine) {
            void saver.overwrite(conflict.version, {
                content: JSON.stringify(draftRef.current),
            });
        } else {
            saver.adopt(conflict.version);
            const next = draftOf(conflict);
            draftRef.current = next;
            setDraft(next);
        }
        setConflict(null);
    };

    const full = form.isOpen && isFull(draft.responseLimit, count);

    return (
        <>
            <Head title={`${draft.title || UNTITLED_FORM} の編集`} />
            <div className="sticky top-12 z-10 -mx-3 mb-4 border-b border-border bg-background/95 px-3 pt-2 backdrop-blur sm:-mx-6 sm:px-6">
                <div className="flex flex-wrap items-center gap-2">
                    <StatusBadge
                        status={
                            form.isOpen
                                ? full
                                    ? "closed"
                                    : "open"
                                : form.status
                        }
                    />
                    <span
                        className={cn(
                            "min-w-0 flex-1 truncate text-xs",
                            status === "conflict" || status === "error"
                                ? "text-destructive"
                                : "text-muted-foreground",
                        )}
                        role="status"
                    >
                        {STATUS_TEXT[status]}
                    </span>
                    <Link
                        href={`/forms/${form.id}`}
                        title="プレビュー"
                        aria-label="プレビュー"
                        className="rounded-full p-2 text-muted-foreground hover:bg-accent hover:text-foreground"
                    >
                        <Eye className="size-5" aria-hidden />
                    </Link>
                    {form.isOpen ? (
                        <Button
                            size="sm"
                            shape="pill"
                            variant="outline"
                            onClick={() => void changeStatus("closed")}
                        >
                            締め切る
                        </Button>
                    ) : (
                        <Button
                            size="sm"
                            shape="pill"
                            onClick={() => void changeStatus("open")}
                        >
                            {form.status === "draft"
                                ? "受け付けを始める"
                                : "受け付けを再開"}
                        </Button>
                    )}
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <button
                                type="button"
                                aria-label="そのほかの操作"
                                className="rounded-full p-2 text-muted-foreground hover:bg-accent hover:text-foreground"
                            >
                                <MoreHorizontal
                                    className="size-5"
                                    aria-hidden
                                />
                            </button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuItem onSelect={() => void copyLink()}>
                                <Link2 className="size-4" aria-hidden />
                                回答のリンクをコピー
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                onSelect={() =>
                                    void saver
                                        .flush()
                                        .then(() =>
                                            router.post(
                                                `/forms/${form.id}/copy`,
                                            ),
                                        )
                                }
                            >
                                <Copy className="size-4" aria-hidden />
                                コピーを作る
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                onSelect={() => void remove()}
                                variant="destructive"
                            >
                                <Trash2 className="size-4" aria-hidden />
                                削除
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
                <nav
                    className="mt-1 flex justify-center gap-1"
                    aria-label="編集の画面"
                >
                    {(
                        [
                            ["questions", "質問"],
                            [
                                "responses",
                                `回答${count > 0 ? ` ${count}` : ""}`,
                            ],
                            ["settings", "設定"],
                        ] as const
                    ).map(([key, label]) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() => setTab(key)}
                            aria-current={tab === key ? "page" : undefined}
                            className={cn(
                                "border-b-4 px-4 py-2 text-sm",
                                tab === key
                                    ? "border-primary text-primary"
                                    : "border-transparent text-muted-foreground hover:text-foreground",
                            )}
                        >
                            {label}
                        </button>
                    ))}
                </nav>
            </div>

            {copied && (
                <p className="mb-3 rounded-lg bg-primary px-4 py-2 text-sm text-primary-foreground">
                    回答のリンクをコピーしました
                </p>
            )}
            {full && (
                <p className="mb-3 rounded-lg bg-accent px-4 py-2 text-sm">
                    先着 {draft.responseLimit}
                    人に達したので、受け付けを終えています。設定で人数を増やすか回答を消すと、また受け付けます。
                </p>
            )}
            {error && (
                <p className="mb-3 rounded-lg bg-destructive/10 px-4 py-2 text-sm text-destructive">
                    {error}
                </p>
            )}
            {conflict && (
                <FormCard className="mb-4 border-destructive">
                    <p className="mb-3 text-sm">
                        このアンケートは、ほかの画面（またはほかのタブ）で変更されました。どちらを残しますか？
                    </p>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            size="sm"
                            shape="pill"
                            variant="outline"
                            onClick={() => resolveConflict(false)}
                        >
                            向こうの変更を読み込む
                        </Button>
                        <Button
                            size="sm"
                            shape="pill"
                            onClick={() => resolveConflict(true)}
                        >
                            この画面の内容で上書き
                        </Button>
                    </div>
                </FormCard>
            )}

            {tab === "questions" && (
                <div className="flex flex-col gap-4">
                    <FormCard accent onClick={() => setActive(null)}>
                        <input
                            value={draft.title}
                            maxLength={200}
                            onChange={(e) => update({ title: e.target.value })}
                            placeholder={UNTITLED_FORM}
                            aria-label="アンケートの題"
                            className="w-full border-b border-transparent bg-transparent py-1 text-2xl outline-none hover:border-input focus:border-primary"
                        />
                        <textarea
                            value={draft.description}
                            maxLength={5000}
                            rows={Math.min(
                                8,
                                Math.max(
                                    1,
                                    draft.description.split("\n").length,
                                ),
                            )}
                            onChange={(e) =>
                                update({ description: e.target.value })
                            }
                            placeholder="アンケートの説明"
                            aria-label="アンケートの説明"
                            className="mt-2 w-full resize-y border-b border-transparent bg-transparent py-1 text-sm outline-none hover:border-input focus:border-primary"
                        />
                        {count > 0 && (
                            <p className="mt-2 text-xs text-muted-foreground">
                                回答が {count}
                                件あります。質問や選択肢を変えると、集計はいまの質問に合わせて出ます。
                            </p>
                        )}
                    </FormCard>
                    {draft.questions.map((q, i) => (
                        <div key={q.id} className="flex flex-col gap-3">
                            <QuestionEditor
                                q={q}
                                active={active === q.id}
                                first={i === 0}
                                last={i === draft.questions.length - 1}
                                onActivate={() => setActive(q.id)}
                                onChange={(next) =>
                                    setQuestions((list) =>
                                        list.map((x) =>
                                            x.id === q.id ? next : x,
                                        ),
                                    )
                                }
                                onDuplicate={() => {
                                    const id = newId();
                                    setQuestions((list) =>
                                        duplicate(list, i, id),
                                    );
                                    setActive(id);
                                }}
                                onRemove={() => {
                                    setQuestions((list) =>
                                        list.filter((x) => x.id !== q.id),
                                    );
                                    setActive(
                                        draft.questions[i + 1]?.id ??
                                            draft.questions[i - 1]?.id ??
                                            null,
                                    );
                                }}
                                onMove={(d) =>
                                    setQuestions((list) => move(list, i, i + d))
                                }
                            />
                            {active === q.id && <AddBar onAdd={addQuestion} />}
                        </div>
                    ))}
                    {(active === null || draft.questions.length === 0) && (
                        <AddBar onAdd={addQuestion} />
                    )}
                </div>
            )}

            {tab === "responses" && (
                <ResultsView
                    formId={form.id}
                    questions={draft.questions}
                    anonymous={draft.anonymous}
                    onCount={setCount}
                />
            )}

            {tab === "settings" && (
                <div className="flex flex-col gap-4">
                    <FormCard>
                        <Heading as="h2" variant="section" className="mb-3">
                            だれに答えてもらうか
                        </Heading>
                        <div className="flex flex-col gap-3 sm:flex-row">
                            <Select
                                className="sm:w-56"
                                value={
                                    draft.scope === "group"
                                        ? String(draft.groupId ?? "")
                                        : "members"
                                }
                                onChange={(e) =>
                                    e.target.value === "members"
                                        ? update({
                                              scope: "members",
                                              groupId: null,
                                          })
                                        : update({
                                              scope: "group",
                                              groupId: Number(e.target.value),
                                          })
                                }
                                aria-label="回答する人"
                            >
                                <option value="members">メンバー全員</option>
                                {draft.scope === "group" &&
                                    draft.groupId !== null &&
                                    !groups.some(
                                        (g) => g.id === draft.groupId,
                                    ) && (
                                        <option value={String(draft.groupId)}>
                                            {form.group?.name ?? "グループ"}
                                        </option>
                                    )}
                                {groups.map((g) => (
                                    <option key={g.id} value={String(g.id)}>
                                        グループ: {g.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <p className="mt-2 text-xs text-muted-foreground">
                            グループにすると、そのグループのメンバーだけが見て答えられます。
                        </p>
                    </FormCard>
                    <FormCard className="flex flex-col divide-y divide-border">
                        <Setting
                            title="匿名で集める"
                            note="回答した人の名前を、作ったあなたにも出しません（一人一回の確かめには使います）"
                            checked={draft.anonymous}
                            onChange={(v) => update({ anonymous: v })}
                        />
                        <Setting
                            title="送ったあとに回答を編集できる"
                            note="受付中のあいだ、自分の回答を書き直せます"
                            checked={draft.allowEdit}
                            onChange={(v) => update({ allowEdit: v })}
                        />
                        <Setting
                            title="結果の概要を回答者に見せる"
                            note="答えた人（締め切り後は対象の人みんな）が、集計（グラフと記述の答え）を見られます。名前は出ません"
                            checked={draft.showSummary}
                            onChange={(v) => update({ showSummary: v })}
                        />
                    </FormCard>
                    <FormCard>
                        <Heading as="h2" variant="section" className="mb-1">
                            締め切り
                        </Heading>
                        <p className="mb-3 text-xs text-muted-foreground">
                            この日時を過ぎると、自動で受け付けを止めます。空なら手で締め切るまで受け付けます。
                        </p>
                        <div className="flex items-center gap-2">
                            <Input
                                type="datetime-local"
                                className="w-auto"
                                value={toLocalInput(draft.closesAt)}
                                onChange={(e) =>
                                    update({
                                        closesAt: fromLocalInput(
                                            e.target.value,
                                        ),
                                    })
                                }
                                aria-label="締め切りの日時"
                            />
                            {draft.closesAt && (
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    shape="pill"
                                    onClick={() => update({ closesAt: null })}
                                >
                                    外す
                                </Button>
                            )}
                        </div>
                    </FormCard>
                    {finishOn && (
                        <>
                            <FormCard>
                                <Heading
                                    as="h2"
                                    variant="section"
                                    className="mb-1"
                                >
                                    先着の人数
                                </Heading>
                                <p className="mb-3 text-xs text-muted-foreground">
                                    この人数が答えると、自動で受け付けを止めます。空なら何人でも答えられます。答えた人は、止まったあとも自分の回答を書き直せます（上の設定で許しているとき）。
                                </p>
                                <div className="flex items-center gap-2">
                                    <Input
                                        type="number"
                                        inputMode="numeric"
                                        min={1}
                                        max={100000}
                                        className="w-28"
                                        value={draft.responseLimit ?? ""}
                                        onChange={(e) =>
                                            update({
                                                responseLimit: toLimit(
                                                    e.target.value,
                                                ),
                                            })
                                        }
                                        aria-label="先着の人数"
                                    />
                                    <span className="text-sm">人まで</span>
                                    {draft.responseLimit !== null && (
                                        <span className="text-xs text-muted-foreground">
                                            いまの回答 {count}件
                                        </span>
                                    )}
                                </div>
                            </FormCard>
                            <FormCard>
                                <Heading
                                    as="h2"
                                    variant="section"
                                    className="mb-1"
                                >
                                    送ったあとに出す文
                                </Heading>
                                <p className="mb-3 text-xs text-muted-foreground">
                                    答えた人だけに見えます。あとから開いたときにも出ます。
                                </p>
                                <Textarea
                                    rows={4}
                                    maxLength={2000}
                                    value={draft.thanks}
                                    onChange={(e) =>
                                        update({ thanks: e.target.value })
                                    }
                                    placeholder="例: ありがとうございます。当日は 9 時に入口へ来てください。"
                                    aria-label="送ったあとに出す文"
                                />
                            </FormCard>
                        </>
                    )}
                </div>
            )}
        </>
    );
}

FormEdit.layout = () => FormsShell;

function Setting({
    title,
    note,
    checked,
    onChange,
}: {
    title: string;
    note: string;
    checked: boolean;
    onChange: (v: boolean) => void;
}) {
    return (
        <div className="flex items-center gap-4 py-3 first:pt-0 last:pb-0">
            <div className="min-w-0 flex-1">
                <p>{title}</p>
                <p className="text-xs text-muted-foreground">{note}</p>
            </div>
            <Toggle checked={checked} onChange={onChange} label={title} />
        </div>
    );
}

async function send(
    id: number,
    patch: DocPatch,
    version: number,
    onInvalid: (message: string) => void,
): Promise<SendResult<{ status: FormStatus }, EditorForm>> {
    const res = await fetch(`/forms/${id}/save`, {
        method: "POST",
        headers: {
            ...xsrfHeader(),
            Accept: "application/json",
            "Content-Type": "application/json",
        },
        credentials: "same-origin",
        body: JSON.stringify({ content: patch.content, version }),
    });
    if (res.status === 409) {
        const body = (await res.json()) as { form: EditorForm };
        return { kind: "conflict", latest: body.form };
    }
    if (res.status === 422) {
        const body = (await res.json()) as { message?: string };
        onInvalid(body.message ?? "保存できませんでした");
        return { kind: "error" };
    }
    if (!res.ok) {
        return { kind: "error" };
    }
    const body = (await res.json()) as { version: number; status: FormStatus };
    return {
        kind: "saved",
        version: body.version,
        saved: { status: body.status },
    };
}

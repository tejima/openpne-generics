import { Head, Link, router, usePage } from "@inertiajs/react";
import { BarChart3, CheckCircle2, Eye, Pencil, Phone } from "lucide-react";
import { useEffect, useState, type FormEvent } from "react";
import { Avatar } from "@/components/avatar";
import { FormCard, FormsShell } from "@/components/priv8-forms-shell";
import { KitTalk, useKitTalk } from "@/components/priv8-kit-talk";
import { Timestamp } from "@/components/timestamp";
import { Heading } from "@/components/ui/heading";
import { UserText } from "@/components/user-text";
import { Button } from "@/components/ui/button";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { cn } from "@/lib/utils";
import { AnswerField, toPayload } from "./answer-field";
import { StatusBadge } from "./status-badge";
import { missingRequired } from "./questions";
import { ResultsView } from "./results-view";
import type { AnswerValue, FormShowProps, Question } from "./types";
import { UNTITLED_FORM } from "./types";

/** priv8: アンケートに答える画面（/forms/{id}）。作った人には下書きのプレビューにもなる。 */
export default function FormShow() {
    const {
        form,
        myResponse,
        canAnswer,
        isOwner,
        isAudience,
        canSeeSummary,
        sent,
        thanks,
        someone,
        errors,
    } = usePage<FormShowProps>().props;
    const [answers, setAnswers] = useState<Record<string, AnswerValue>>(() => ({
        ...(myResponse?.answers ?? {}),
    }));
    const [other, setOther] = useState<Record<string, string>>(() => ({
        ...(myResponse?.other ?? {}),
    }));
    const [editing, setEditing] = useState(myResponse === null);
    // 電話などで聞いた人の分を、作った人が代わりに入れる画面（someone に、もう入れた人の名前）
    const filling = someone !== undefined;
    const [who, setWho] = useState("");
    const [missing, setMissing] = useState<string[]>([]);
    const [sending, setSending] = useState(false);
    const [summary, setSummary] = useState(false);
    // Flow の「結果を見る」（kit-moments）から来たら、結果を開いておく
    useEffect(() => {
        if (window.location.hash === "#results") setSummary(true);
    }, []);
    const serverErrors = (errors ?? {}) as Record<string, string>;
    const title = form.title || UNTITLED_FORM;
    const talkOn = useKitTalk();

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const payload = {
            answers: toPayload(answers),
            other: Object.fromEntries(
                Object.entries(other).filter(([, v]) => v.trim() !== ""),
            ),
        };
        if (filling) {
            router.post(
                `/forms/${form.id}/someone`,
                { ...payload, name: who },
                {
                    preserveState: "errors",
                    onStart: () => setSending(true),
                    onFinish: () => setSending(false),
                },
            );
            return;
        }
        const empty = missingRequired(form.questions, payload);
        setMissing(empty);
        if (empty.length > 0) {
            document
                .getElementById(`q-${empty[0]}-card`)
                ?.scrollIntoView({ behavior: "smooth", block: "center" });
            return;
        }
        setSending(true);
        router.post(`/forms/${form.id}/respond`, payload, {
            preserveScroll: true,
            onSuccess: () => setEditing(false),
            onFinish: () => setSending(false),
        });
    };

    const full = form.placesLeft === 0;
    const done = myResponse !== null && !editing;

    return (
        <>
            <Head title={title} />
            {isOwner && (
                <div className="mb-3 flex flex-wrap items-center gap-2 rounded-xl bg-accent px-4 py-2 text-sm">
                    <Eye className="size-4 shrink-0" aria-hidden />
                    <span className="min-w-60 flex-1">
                        {form.status === "draft"
                            ? "プレビュー（まだ受け付けを始めていません）"
                            : filling
                              ? "電話などで聞いた人の分を入れています"
                              : "あなたが作ったアンケートです"}
                    </span>
                    {form.status === "open" && !form.anonymous && (
                        <Link
                            href={
                                filling
                                    ? `/forms/${form.id}`
                                    : `/forms/${form.id}/someone`
                            }
                            className="inline-flex items-center gap-1 rounded-full bg-card px-3 py-1 hover:bg-background"
                        >
                            <Phone className="size-3.5" aria-hidden />
                            {filling
                                ? "自分の回答に戻る"
                                : "電話で聞いた人の分を入れる"}
                        </Link>
                    )}
                    <Link
                        href={`/forms/${form.id}/edit`}
                        className="inline-flex items-center gap-1 rounded-full bg-card px-3 py-1 hover:bg-background"
                    >
                        <Pencil className="size-3.5" aria-hidden />
                        編集
                    </Link>
                </div>
            )}

            <div className="flex flex-col gap-4">
                <FormCard accent>
                    <div className="mb-2 flex items-start gap-2">
                        <Heading variant="display" className="min-w-0 flex-1">
                            {title}
                        </Heading>
                        <StatusBadge status={form.status} />
                    </div>
                    {form.description && (
                        <p className="mb-3 whitespace-pre-wrap break-words text-sm">
                            {form.description}
                        </p>
                    )}
                    <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                        {form.owner && (
                            <span className="flex items-center gap-1.5">
                                <Avatar
                                    id={form.owner.id}
                                    name={form.owner.name}
                                    src={form.owner.imageUrl}
                                    color={form.owner.avatarColor}
                                    isAi={form.owner.isAi}
                                    size="xs"
                                    decorative
                                />
                                {form.owner.name}
                            </span>
                        )}
                        <span>
                            {form.scope === "group"
                                ? `${form.group?.name ?? "グループ"} のメンバー`
                                : "メンバー全員"}
                        </span>
                        {form.closesAt && (
                            <span>
                                締め切り{" "}
                                <Timestamp
                                    at={form.closesAt}
                                    preset="listStamp"
                                />
                            </span>
                        )}
                        {form.responseLimit !== null && (
                            <span>
                                先着 {form.responseLimit}人（
                                {full
                                    ? "定員に達しました"
                                    : `あと ${form.placesLeft}人`}
                                ）
                            </span>
                        )}
                        <span>
                            {form.anonymous
                                ? "匿名（作った人にも名前は見えません）"
                                : "名前が作った人に見えます"}
                        </span>
                    </div>
                    {form.questions.some((q) => q.required) && !done && (
                        <p className="mt-3 text-xs text-destructive">
                            * は必須の質問です
                        </p>
                    )}
                </FormCard>

                {done ? (
                    <FormCard className="text-center">
                        <CheckCircle2
                            className="mx-auto mb-2 size-10 text-primary"
                            aria-hidden
                        />
                        <Heading as="h2" variant="group">
                            {sent ? "回答を記録しました" : "回答済みです"}
                        </Heading>
                        {myResponse?.submittedAt && (
                            <p className="mb-4 text-xs text-muted-foreground">
                                <Timestamp
                                    at={myResponse.submittedAt}
                                    preset="listStamp"
                                />{" "}
                                に送信
                            </p>
                        )}
                        {thanks && (
                            <p className="mx-auto mb-5 w-fit max-w-full whitespace-pre-wrap break-words text-left">
                                <UserText text={thanks} />
                            </p>
                        )}
                        <div className="flex flex-wrap justify-center gap-2">
                            {canAnswer && (
                                <Button
                                    variant="outline"
                                    shape="pill"
                                    onClick={() => setEditing(true)}
                                >
                                    回答を編集
                                </Button>
                            )}
                            {canSeeSummary && (
                                <Button
                                    variant="outline"
                                    shape="pill"
                                    onClick={() => setSummary((s) => !s)}
                                >
                                    <BarChart3 className="size-4" aria-hidden />
                                    {summary
                                        ? "結果を閉じる"
                                        : "結果の概要を見る"}
                                </Button>
                            )}
                            <Button
                                variant="ghost"
                                shape="pill"
                                onClick={() => router.get("/forms")}
                            >
                                Form の一覧へ
                            </Button>
                        </div>
                    </FormCard>
                ) : !canAnswer && !isOwner ? (
                    <FormCard className="text-center text-sm text-muted-foreground">
                        {isAudience
                            ? full
                                ? "定員に達したため、受け付けを終えました"
                                : "このアンケートは締め切られました"
                            : "このアンケートの対象ではありません"}
                        {canSeeSummary && (
                            <div className="mt-3">
                                <Button
                                    variant="outline"
                                    shape="pill"
                                    onClick={() => setSummary((s) => !s)}
                                >
                                    <BarChart3 className="size-4" aria-hidden />
                                    {summary
                                        ? "結果を閉じる"
                                        : "結果の概要を見る"}
                                </Button>
                            </div>
                        )}
                    </FormCard>
                ) : (
                    <form
                        onSubmit={submit}
                        className="flex flex-col gap-4"
                        noValidate
                    >
                        {someone && (
                            <FormCard>
                                {sent && (
                                    <p
                                        role="status"
                                        className="mb-4 flex items-center gap-2 text-sm"
                                    >
                                        <CheckCircle2
                                            className="size-5 text-primary"
                                            aria-hidden
                                        />
                                        入れました。続けて、次の人の分も入れられます
                                    </p>
                                )}
                                <Field
                                    label="だれの分ですか"
                                    required
                                    error={serverErrors.name}
                                    help="結果に「幹事が記入」と付きます。同じ名前でもう一度入れると、書き直せます。本人があとから答えたら、結果の「個別」から、こちらを消してください。"
                                >
                                    <Input
                                        value={who}
                                        maxLength={50}
                                        onChange={(e) => setWho(e.target.value)}
                                    />
                                </Field>
                                {someone.length > 0 && (
                                    <p className="mt-3 text-sm text-muted-foreground">
                                        入れた人: {someone.join("、")}
                                    </p>
                                )}
                            </FormCard>
                        )}
                        {form.questions.map((q) => (
                            <QuestionCard
                                key={q.id}
                                q={q}
                                value={answers[q.id]}
                                other={other[q.id] ?? ""}
                                error={
                                    serverErrors[`q.${q.id}`] ??
                                    (missing.includes(q.id)
                                        ? "この質問は回答が必要です"
                                        : undefined)
                                }
                                disabled={!canAnswer}
                                onChange={(v, o) => {
                                    setAnswers((a) => {
                                        const next = { ...a };
                                        if (v === undefined) {
                                            delete next[q.id];
                                        } else {
                                            next[q.id] = v;
                                        }
                                        return next;
                                    });
                                    setOther((x) => ({ ...x, [q.id]: o }));
                                    setMissing((m) =>
                                        m.filter((id) => id !== q.id),
                                    );
                                }}
                            />
                        ))}
                        {serverErrors.form && (
                            <p className="text-sm text-destructive">
                                {serverErrors.form}
                            </p>
                        )}
                        <div className="flex items-center gap-3">
                            <Button
                                type="submit"
                                shape="pill"
                                loading={sending}
                                disabled={!canAnswer}
                            >
                                {filling
                                    ? "この人の分を入れる"
                                    : myResponse
                                      ? "回答を更新"
                                      : "送信"}
                            </Button>
                            {myResponse && (
                                <Button
                                    variant="ghost"
                                    shape="pill"
                                    onClick={() => setEditing(false)}
                                >
                                    やめる
                                </Button>
                            )}
                            {!canAnswer && isOwner && (
                                <span className="text-xs text-muted-foreground">
                                    {full
                                        ? "定員に達しています"
                                        : "受け付けを始めると送れます"}
                                </span>
                            )}
                        </div>
                    </form>
                )}

                {summary && canSeeSummary && (
                    <ResultsView
                        formId={form.id}
                        questions={form.questions}
                        anonymous={form.anonymous}
                    />
                )}

                {talkOn && form.status !== "draft" && (
                    <FormCard>
                        <KitTalk href={`/forms/${form.id}`} />
                    </FormCard>
                )}
            </div>
        </>
    );
}

FormShow.layout = () => FormsShell;

function QuestionCard({
    q,
    value,
    other,
    error,
    disabled,
    onChange,
}: {
    q: Question;
    value: AnswerValue | undefined;
    other: string;
    error?: string;
    disabled: boolean;
    onChange: (v: AnswerValue | undefined, o: string) => void;
}) {
    if (q.type === "section") {
        return (
            <div className="mt-2 rounded-xl bg-primary px-5 py-4 text-primary-foreground shadow-sm">
                <h2 className="text-lg break-words">{q.title || "見出し"}</h2>
                {q.description && (
                    <p className="mt-1 whitespace-pre-wrap break-words text-sm opacity-90">
                        {q.description}
                    </p>
                )}
            </div>
        );
    }
    return (
        <FormCard
            id={`q-${q.id}-card`}
            className={cn(error && "border-destructive")}
        >
            <Heading
                as="h3"
                variant="section"
                id={`q-${q.id}-title`}
                className="mb-1 break-words"
            >
                {q.title || "（無題の質問）"}
                {q.required && <span className="ml-1 text-destructive">*</span>}
            </Heading>
            {q.description && (
                <p className="mb-3 whitespace-pre-wrap break-words text-sm text-muted-foreground">
                    {q.description}
                </p>
            )}
            <div className="mt-3">
                <AnswerField
                    q={q}
                    value={value}
                    other={other}
                    onChange={onChange}
                    disabled={disabled}
                    invalid={!!error}
                />
            </div>
            {error && <p className="mt-2 text-sm text-destructive">{error}</p>}
        </FormCard>
    );
}

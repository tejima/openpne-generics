import type { PageProps } from "@/types";

/** priv8: アンケート（App\Features\Priv8Forms\FormController）の props。 */

export type QuestionType =
    | "short"
    | "paragraph"
    | "choice"
    | "checkbox"
    | "dropdown"
    | "scale"
    | "date"
    | "section";

export interface Question {
    id: string;
    type: QuestionType;
    title: string;
    description: string;
    required: boolean;
    /** choice・checkbox・dropdown */
    options?: string[];
    /** choice・checkbox の「その他」 */
    other?: boolean;
    /** scale */
    min?: number;
    max?: number;
    minLabel?: string;
    maxLabel?: string;
}

export type FormStatus = "draft" | "open" | "closed";
export type FormScope = "members" | "group";

export interface MemberRef {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}

export interface FormRow {
    id: number;
    title: string;
    status: FormStatus;
    scope: FormScope;
    group: { id: number; name: string } | null;
    closesAt: string | null;
    updatedAt: string | null;
}

export interface PublicForm extends FormRow {
    description: string;
    questions: Question[];
    anonymous: boolean;
    allowEdit: boolean;
    /** 先着の人数（決めていなければ null）と、その残り */
    responseLimit: number | null;
    placesLeft: number | null;
    owner: MemberRef | null;
}

export interface EditorForm extends PublicForm {
    groupId: number | null;
    showSummary: boolean;
    /** 送ったあとに出す文 */
    thanks: string;
    /** 定員を除いた受付の状態（受付中で、締め切りの日時の前） */
    isOpen: boolean;
    version: number;
}

export type AnswerValue = string | string[] | number;

export interface Answers {
    answers: Record<string, AnswerValue>;
    other: Record<string, string>;
}

export interface FormsIndexProps extends PageProps {
    mine: (FormRow & { responseCount: number })[];
    addressed: (FormRow & { owner: MemberRef | null; answered: boolean })[];
    filter: { id: number; name: string } | null;
}

export interface FormShowProps extends PageProps {
    form: PublicForm;
    myResponse: (Answers & { submittedAt: string | null }) | null;
    canAnswer: boolean;
    isOwner: boolean;
    isAudience: boolean;
    canSeeSummary: boolean;
    sent: boolean;
    /** 送ったあとに出す文（答えた人にだけ届く） */
    thanks: string | null;
    /** 電話などで聞いた人の分を入れる画面だけ。もう入れた人の名前 */
    someone?: string[];
}

export interface FormEditProps extends PageProps {
    form: EditorForm;
    groups: { id: number; name: string }[];
    responseCount: number;
    /** 送ったあとの文と先着の人数を決められるか（PRIV8_FORM_FINISH） */
    finishOn: boolean;
    tab: "questions" | "responses" | "settings";
}

export interface SummaryRow {
    id: string;
    type: QuestionType;
    title: string;
    answered: number;
    counts?: { label: string; count: number }[];
    otherCount?: number;
    others?: string[];
    average?: number | null;
    minLabel?: string;
    maxLabel?: string;
    texts?: string[];
}

export interface IndividualResponse {
    id: number;
    number: number;
    member: MemberRef | null;
    /** 作った人が代わりに入れたときの、その人の名前 */
    proxyName: string | null;
    submittedAt: string | null;
    answers: Record<string, AnswerValue>;
    other: Record<string, string>;
}

export interface Results {
    total: number;
    summary: SummaryRow[];
    responses: IndividualResponse[] | null;
}

export const UNTITLED_FORM = "無題のアンケート";

export const STATUS_LABEL: Record<FormStatus, string> = {
    draft: "下書き",
    open: "受付中",
    closed: "締め切り",
};

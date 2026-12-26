import type { GridImage } from '@/components/image-grid';
import type { LinkCardControl, LinkCardData } from '@/components/link-card';
import type { AttachmentFile } from '@/types';
import type { FlowMark } from '@/lib/priv8-flow-moments';
/**
 * priv8: Discord 風のフロー（pages/priv8/flow.tsx）の、表示の組み立て。
 * メッセージの形は既存のトークの JSON（GroupMessageSerializer::message）のうち使う分だけ。
 */
export interface FlowMessage {
    id: number;
    body: string | null;
    createdAt: string;
    cursor: string;
    author: { id: number; name: string; imageUrl: string | null; avatarColor: string | null; isAi: boolean } | null;
    /** 上流のトークの images（画像。押すと大きく開く、components/image-grid） */
    images: GridImage[];
    /** 画像でない添付（PDF など。上流のトークの files） */
    files?: AttachmentFile[];
    /** 本文の最初の URL のカード（上流のトークの linkCard。読み込み中・無いときは null） */
    linkCard?: LinkCardData | null;
    /** カードの出し消し（書いた人だけ。上流のトークの linkCardControl） */
    linkCardControl?: LinkCardControl | null;
    /** 消せるか（自分のメッセージ、またはグループの管理者。上流のトークの canDelete） */
    canDelete?: boolean;
    reactions: { emoji: string; count: number; mine: boolean }[];
    mentions?: { memberId: number; offset: number; length: number }[];
    /** 返信した先（上流のトークの inReplyTo。一段だけ、消されていたら deleted） */
    inReplyTo?: FlowReplyRef | null;
    /** 選択肢のボタン（priv8-flow-choices、App\Features\Priv8Flow\TalkChoices::forWeb）。付いていないメッセージには無い */
    choices?: FlowChoices;
    /** 通知の控え（App\Features\Priv8PrivateChannel\Receipts）。プライベートチャンネルの控えにだけ付く */
    receipt?: { label: string; url: string | null; /** DM の中身。ほかの通知では null */ text: string | null };
}

export interface FlowChoices {
    options: string[];
    /** 押せる人。null はルームのメンバー（問いを出した人を除く） */
    allowed: number[] | null;
    /** 上流のトークの画面向けに本文の末尾に書き足した選択肢。Flow はボタンで出すので本文から外す */
    suffix: string | null;
    canAnswer: boolean;
    answer: { index: number; memberId: number | null; memberName: string | null; messageId: number | null } | null;
}

/** 本文から、選択肢の書き足し（suffix）を外す */
export function bodyWithoutChoices(m: FlowMessage): string | null {
    const suffix = m.choices?.suffix;
    return suffix && m.body?.endsWith(suffix) ? m.body.slice(0, -suffix.length) : m.body;
}

/**
 * まだ決まっていない選択肢に、その答え（選択肢の文字を本文にした返信）が届いていたら、閉じた形にする。
 * ほかの人が押したのを、次の読み込みを待たずに映すため。正しい答えはサーバーが持ち、読み直せばそれになる。
 */
export function settleChoices(messages: FlowMessage[]): FlowMessage[] {
    const open = new Map<number, number>();
    messages.forEach((m, i) => {
        if (m.choices && !m.choices.answer) open.set(m.id, i);
    });
    if (open.size === 0) return messages;
    const out = [...messages];
    for (const m of messages) {
        const ref = m.inReplyTo;
        if (!ref || ref.deleted || !open.has(ref.id)) continue;
        const i = open.get(ref.id) ?? -1;
        const q = out[i];
        if (!q?.choices) continue;
        const index = q.choices.options.indexOf(m.body ?? '');
        if (index < 0 || (q.choices.allowed && !q.choices.allowed.includes(m.author?.id ?? -1))) continue;
        out[i] = { ...q, choices: { ...q.choices, canAnswer: false, answer: { index, memberId: m.author?.id ?? null, memberName: m.author?.name ?? null, messageId: m.id } } };
        open.delete(ref.id);
    }
    return out;
}

export type FlowReplyRef =
    | { deleted: false; id: number; cursor: string; author: FlowMessage['author']; excerpt: string; thumbnailUrl: string | null }
    | { deleted: true };

/** 同じ人が続けて書いたら、7分までは一つのまとまりにする（Discord と同じ） */
export const RUN_GAP_MS = 7 * 60 * 1000;

export interface FlowRun {
    newDay: boolean;
    /** このまとまりの上に「新着」の線を引く */
    unreadLine: boolean;
    first: FlowMessage;
    messages: FlowMessage[];
    /** このまとまりの上に挟む線（時間の枠の開始・終わり、物の節目） */
    marks?: FlowMark[];
}

const dayKey = (iso: string) => {
    const d = new Date(iso);
    return `${d.getFullYear()}-${d.getMonth()}-${d.getDate()}`;
};

/** unreadBefore: 「新着」の線を引くメッセージの id（そこでまとまりを切る、Discord と同じ） */
export function groupRuns(messages: FlowMessage[], unreadBefore: number | null = null, marks: FlowMark[] = []): FlowRun[] {
    const runs: FlowRun[] = [];
    let prev: FlowMessage | null = null;
    let next = 0;
    for (const m of messages) {
        const newDay = prev === null || dayKey(prev.createdAt) !== dayKey(m.createdAt);
        const unreadLine = m.id === unreadBefore;
        // この書き込みまでに来た枠の線（時刻が同じなら線を先に）
        const at = new Date(m.createdAt).getTime();
        const before: FlowMark[] = [];
        for (let mark = marks[next]; mark !== undefined && new Date(mark.at).getTime() <= at; mark = marks[++next]) before.push(mark);
        const sameRun =
            prev !== null &&
            !unreadLine &&
            before.length === 0 &&
            !newDay &&
            prev.author?.id === m.author?.id &&
            m.author !== null &&
            // 返信は引用を上に出すので、いつも新しいまとまりにする（Discord と同じ）
            m.inReplyTo == null &&
            new Date(m.createdAt).getTime() - new Date(prev.createdAt).getTime() < RUN_GAP_MS;
        const last = runs.at(-1);
        if (sameRun && last) {
            last.messages.push(m);
        } else {
            runs.push({ newDay, unreadLine, first: m, messages: [m], ...(before.length > 0 ? { marks: before } : {}) });
        }
        prev = m;
    }
    return runs;
}

/** id で重ねずに、古い順に並べる（あとから来た同じ id は新しいほうで置き換える） */
export function mergeMessages(a: FlowMessage[], b: FlowMessage[]): FlowMessage[] {
    const byId = new Map<number, FlowMessage>();
    for (const m of [...a, ...b]) byId.set(m.id, m);
    return settleChoices([...byId.values()].sort((x, y) => x.createdAt.localeCompare(y.createdAt) || x.id - y.id));
}

/** 画面に残しておく書き込みの数。長く遡ってもこれ以上は増やさず、遠いものを外す（flow-endless-scale） */
export const KEEP_MESSAGES = 200;

/**
 * 見ている書き込みを真ん中にして、max 件だけ残す。外したものは、近づいたら読み直す。
 * 見ている書き込みが分からないとき（null・一覧にない）は、下（新しい側）を残す。
 */
export function keepAround(messages: FlowMessage[], lookingAt: number | null, max: number = KEEP_MESSAGES): { messages: FlowMessage[]; cutOlder: boolean; cutNewer: boolean } {
    const over = messages.length - max;
    if (over <= 0) return { messages, cutOlder: false, cutNewer: false };
    const at = lookingAt === null ? -1 : messages.findIndex((m) => m.id === lookingAt);
    const start = at < 0 ? over : Math.min(over, Math.max(0, at - Math.floor(max / 2)));
    return { messages: messages.slice(start, start + max), cutOlder: start > 0, cutNewer: start < over };
}

const pad = (n: number) => String(n).padStart(2, '0');

export function timeLabel(iso: string): string {
    const d = new Date(iso);
    return `${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

export function dayLabel(iso: string, now: Date = new Date()): string {
    const d = new Date(iso);
    const days = Math.round((new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime() - new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime()) / 86_400_000);
    if (days === 0) return '今日';
    if (days === 1) return '昨日';
    return `${d.getFullYear()}年${d.getMonth() + 1}月${d.getDate()}日`;
}

/** 本文を、メンション（offset・length は文字=コードポイントで数える）とそれ以外に分ける */
export function splitMentions(
    body: string,
    mentions: { memberId?: number; offset: number; length: number }[] = [],
): { text: string; mention: boolean; memberId?: number }[] {
    const chars = [...body];
    const out: { text: string; mention: boolean; memberId?: number }[] = [];
    let at = 0;
    for (const m of [...mentions].sort((a, b) => a.offset - b.offset)) {
        if (m.offset < at || m.offset + m.length > chars.length) continue;
        if (m.offset > at) out.push({ text: chars.slice(at, m.offset).join(''), mention: false });
        out.push({ text: chars.slice(m.offset, m.offset + m.length).join(''), mention: true, ...(m.memberId !== undefined ? { memberId: m.memberId } : {}) });
        at = m.offset + m.length;
    }
    if (at < chars.length) out.push({ text: chars.slice(at).join(''), mention: false });
    return out;
}

/** チャンネルごとの未読（FlowController::unread）。未読もメンションもないチャンネルは載らない */
export interface FlowUnread {
    id: number;
    unread: number;
    mentions: number;
    muted: boolean;
}

export interface ChannelMark {
    /** 名前を白・太字にして、左端に白い点 */
    unread: boolean;
    /** 右の赤い数字（0 なら出さない） */
    mentions: number;
}

/**
 * Discord と同じ見せ方: 開いているチャンネルは読んでいるところなので何も出さない。ミュートした
 * チャンネルは太字にしないが、自分へのメンションの数は出す。
 */
/** silenced: 「何も通知しない」にしたチャンネルは、メンションの数も出さない（priv8-flow-notify-more） */
export function channelMark(unread: FlowUnread | undefined, active: boolean, silenced = false): ChannelMark {
    if (!unread || active) return { unread: false, mentions: 0 };
    return { unread: unread.unread > 0 && !unread.muted, mentions: silenced ? 0 : unread.mentions };
}

/** 畳んだカテゴリーでも、開いているチャンネルと、未読・メンションのあるチャンネルは出す（Discord と同じ） */
export function showWhenFolded(mark: ChannelMark, active: boolean): boolean {
    return active || mark.unread || mark.mentions > 0;
}

/**
 * 検索の結果で、探した語を目立たせるために切り分ける（大文字・小文字は区別しない）。
 * 「from:」などの指定は語ではないので除く。
 */
export function searchWords(query: string): string[] {
    return query
        .replace(/\u3000/g, ' ')
        .split(/\s+/)
        .filter((w) => w !== '' && !/^(from|after|before):./i.test(w));
}

export function highlightParts(text: string, words: string[]): { text: string; hit: boolean }[] {
    const usable = words.filter((w) => w !== '');
    if (usable.length === 0) return [{ text, hit: false }];
    const escaped = usable.map((w) => w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).sort((a, b) => b.length - a.length);
    const re = new RegExp(`(${escaped.join('|')})`, 'giu');
    return text
        .split(re)
        .filter((part) => part !== '')
        .map((part) => ({ text: part, hit: usable.some((w) => w.toLowerCase() === part.toLowerCase()) }));
}

/** 書きかけ（polish-flow-draft）。チャンネルごとにこの端末に覚えておく。画像は覚えない */
export interface FlowDraft {
    body: string;
    mentions: { memberId: number; label: string; start: number }[];
}

type DraftStore = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'> & { length: number; key(index: number): string | null };

const DRAFT_PREFIX = 'priv8.flow.draft.';

export function loadDraft(store: DraftStore | null, groupId: number): FlowDraft | null {
    try {
        const raw: unknown = JSON.parse(store?.getItem(DRAFT_PREFIX + groupId) ?? 'null');
        if (raw === null || typeof raw !== 'object') return null;
        const { body, mentions } = raw as Record<string, unknown>;
        if (typeof body !== 'string' || body === '') return null;
        const kept = Array.isArray(mentions)
            ? (mentions as Partial<FlowDraft['mentions'][number]>[]).filter(
                  (m): m is FlowDraft['mentions'][number] =>
                      typeof m === 'object' && (m as unknown) !== null && typeof m.memberId === 'number' && typeof m.label === 'string' && typeof m.start === 'number',
              )
            : [];
        return { body, mentions: kept };
    } catch {
        return null;
    }
}

/** 空になったら消す（一覧の鉛筆の印も消える） */
export function saveDraft(store: DraftStore | null, groupId: number, draft: FlowDraft): void {
    try {
        if (draft.body.trim() === '') store?.removeItem(DRAFT_PREFIX + groupId);
        else store?.setItem(DRAFT_PREFIX + groupId, JSON.stringify(draft));
    } catch {
        // 覚えられない端末では覚えない
    }
}

/** 書きかけのあるチャンネルの id */
export function draftGroupIds(store: DraftStore | null): Set<number> {
    const ids = new Set<number>();
    try {
        for (let i = 0; i < (store?.length ?? 0); i++) {
            const key = store?.key(i);
            if (key?.startsWith(DRAFT_PREFIX)) {
                const id = Number(key.slice(DRAFT_PREFIX.length));
                if (Number.isInteger(id) && id > 0) ids.add(id);
            }
        }
    } catch {
        // 同上
    }
    return ids;
}

/**
 * タブの題の頭（Discord と同じ）: 自分へのメンションがあれば「(数) 」、未読のチャンネルがあれば「• 」。
 * 開いているチャンネルは読んでいるところなので数えない。
 */
export function titlePrefix(unread: FlowUnread[], currentId: number | null): string {
    let mentions = 0;
    let unreadChannels = 0;
    for (const u of unread) {
        const mark = channelMark(u, u.id === currentId);
        mentions += mark.mentions;
        if (mark.unread) unreadChannels++;
    }
    if (mentions > 0) return `(${mentions > 99 ? '99+' : mentions}) `;
    return unreadChannels > 0 ? '• ' : '';
}

/**
 * Alt+↑↓ で移る先（polish-flow-keys）。端では止まる。onlyUnread なら未読・メンションのあるものだけを見る。
 */
export function neighborChannel(ids: number[], currentId: number | null, step: 1 | -1, onlyUnread: Set<number> | null = null): number | null {
    const at = currentId === null ? -1 : ids.indexOf(currentId);
    for (let i = at + step; i >= 0 && i < ids.length; i += step) {
        const id = ids[i]!;
        if (onlyUnread === null || onlyUnread.has(id)) return id;
    }
    return null;
}

/** Ctrl+K の小窓: 名前に打った字を含むもの。頭が合うものを先に */
export function matchChannels<T extends { name: string }>(channels: T[], query: string): T[] {
    const q = query.trim().toLowerCase();
    if (q === '') return channels;
    const hits = channels.filter((c) => c.name.toLowerCase().includes(q));
    return [...hits.filter((c) => c.name.toLowerCase().startsWith(q)), ...hits.filter((c) => !c.name.toLowerCase().startsWith(q))];
}

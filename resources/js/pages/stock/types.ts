/** priv8: Stock（/stock、App\Features\Priv8Stock）の画面に渡る形。 */

export type StockScope = 'public' | 'members';

export interface StockMemberRef {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}

export interface StockPageRef {
    title: string;
    url: string;
    exists: boolean;
    isTalk: boolean;
    subjectUrl: string;
    talkUrl: string;
    /** 「ページ」から見たノート、ノートから見たページがあるか（無ければタブを赤く） */
    otherExists: boolean;
    scope?: StockScope;
    /** どのページを外部に公開するかを決める「公開ページの一覧」か */
    isPublicList?: boolean;
    /** グループと同じ名前のページなら、そのグループ（priv8-stock-group-pages。ログインした人にだけ） */
    group?: { id: number; name: string; url: string } | null;
    /** ウォッチリストに入っているか（タブの ☆。ログインしていなければ false） */
    watched?: boolean;
}

export interface StockRevisionRef {
    id: number;
    createdAt: string | null;
    member: StockMemberRef | null;
    summary: string;
    size: number;
}

export interface StockTocItem {
    level: number;
    id: string;
    text: string;
}

export interface StockShared {
    mainPage: string;
    mainPageUrl: string;
    canEdit: boolean;
    /** 「公開ページの一覧」の住所（ログインしていなければ null） */
    publicListUrl: string | null;
}

export interface StockCategoryRef {
    name: string;
    url: string;
    exists: boolean;
}

export interface StockFileRef {
    name: string;
    url: string;
    width: number | null;
    height: number | null;
    size: number;
    mime: string;
}

export interface StockPageProps {
    stock: StockShared;
    page: StockPageRef;
    html: string;
    toc: StockTocItem[];
    categories: StockCategoryRef[];
    file: StockFileRef | null;
    /** カテゴリのページなら、そのカテゴリのページ */
    categoryMembers: { title: string; url: string }[] | null;
    /** 転送のページから来たとき、その題 */
    redirectedFrom: string | null;
    /** このページ自身が転送のページ（?redirect=no で開いた）なら、その先 */
    redirectTo?: { title: string; url: string } | null;
    oldRevision: (StockRevisionRef & { previousId: number | null; nextId: number | null }) | null;
    lastEdited: StockRevisionRef | null;
}

export interface StockEditProps {
    stock: StockShared;
    page: StockPageRef;
    content: string;
    summary: string;
    baseRevisionId: number | null;
    fromRevision: number | null;
    redlink: boolean;
}

export interface StockHistoryProps {
    stock: StockShared;
    page: StockPageRef;
    revisions: (StockRevisionRef & { sizeDiff: number; isLatest: boolean; isFirst: boolean })[];
}

export type StockDiffRow =
    | { type: 'header'; left: number; right: number }
    | { type: 'context' | 'change' | 'add' | 'del'; left: string | null; right: string | null };

export interface StockDiffProps {
    stock: StockShared;
    page: StockPageRef;
    old: (StockRevisionRef & { previousId: number | null }) | null;
    new: StockRevisionRef & { isLatest: boolean; nextId: number | null };
    rows: StockDiffRow[];
    html: string;
}

export interface StockSearchProps {
    stock: StockShared;
    query: string;
    results: { title: string; url: string; scope: StockScope; snippet: string; size: number; updatedAt: string | null }[];
    createTitle: string | null;
}

export interface StockMissingProps {
    stock: StockShared;
    title: string;
    reason: 'none' | 'login' | 'invalid' | 'revision' | 'special';
    page?: StockPageRef;
}

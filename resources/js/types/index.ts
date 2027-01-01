import type { IdentityColor } from '@/components/sections/identity-visual';
import type { GroupTagGroup } from '@/lib/group-tags';

export interface AuthUser {
    id: number;
    name: string;
    /** Null for a member who signs in with a login ID. */
    email: string | null;
    loginId?: string | null;
    imageUrl: string | null;
    avatarColor: string | null;
    /** Always false — an AI account has no credentials — but the shape is a member reference. */
    isAi: boolean;
    /** `Member::canAccessAdmin()`; never sent about a member other than the viewer. */
    canAccessAdmin?: boolean;
}

export interface LogoImage {
    url: string;
    /** Null when dark mode shows `url` too. */
    darkUrl: string | null;
}

export interface SnsLogo {
    color: string;
    square: LogoImage | null;
    wide: LogoImage | null;
}

export interface UnreadCounts {
    friendRequests: number;
    /** Conversations with something new, not messages. */
    unreadMessages: number;
    notifications: number;
    /** Groups whose talk has something new — rooms, not messages, and never a muted one. */
    groupTalks: number;
}

export interface PersonTile {
    id: number;
    name: string;
    imageUrl: string | null;
    /** The chosen badge color (hex). Required, so a serializer that forgets it fails type-check. */
    avatarColor: string | null;
    isAi: boolean;
    href: string;
}

/** `id` is the group's, not a room's. */
export interface TalkNavRoom {
    id: number;
    name: string;
    imageUrl: string | null;
    color: IdentityColor | null;
    unread: number;
    muted: boolean;
}

/** A slice of the joined room list in the same order, with no previews. */
export interface TalkNavRooms {
    rooms: TalkNavRoom[];
    hasMore: boolean;
}

export type ModernHomeId = 'issue' | 'whats_new';

export type ModernGroupListId = 'talk' | 'group';

/** The feature units an administrator can switch off — the cases of App\Support\Feature. */
export type FeatureKey = 'diary' | 'directMessage' | 'timeline' | 'group' | 'groupTopic' | 'groupEvent' | 'groupTalk' | 'groupCalendar' | 'groupTodo' | 'friend' | 'mcp' | 'reactions' | 'block' | 'uploadFile' | 'stickers' | 'polls';

/** The server's upload contract for the Modern pickers; `shrink` is null while the site has switched the browser-side shrink off. */
export interface ImageUploadPolicy {
    accept: string;
    shrink: { maxEdge: number; asPickedEdge: number; whole: { side: number; pixels: number; jpegBytes: number; pngBytes: number }; pixels: { most: number; row: number }; elongated: { shortEdge: number; longEdge: number }; passthroughBytes: number; maxBytes: number; quality: number; keepsFrames: boolean } | null;
    /** The area picker writes its crop whatever the shrink switch says. */
    crop: { maxBytes: number; quality: number };
    /** The per-file cap on an attachment that is not a picture (AttachmentLimit). */
    attachmentMaxBytes: number;
}

/** A post's attachment that is not a picture: downloaded, never drawn (docs/internals/attachments.md). */
export interface AttachmentFile {
    id: number;
    url: string;
    name: string;
    byteSize: number;
    sizeLabel: string;
    type: string;
}

export interface PasswordHelpNoticeProps {
    kind: 'asked' | 'held';
    id: number;
    helper: string | null;
    device: string | null;
    at: string;
    /** From when the password can be set, or until when the account stays as it is. */
    until: string;
    usable: boolean;
    /** After a helper's reset: until when these identity checks are refused. */
    heldUntil?: string;
    refuses?: string[];
    codeMadeAt?: string | null;
}

/** An entry of the Modern menu: a section by its id, or, with a `url`, a link of the site's own (App\Support\ModernMenu). */
export interface MenuEntry {
    id: string;
    shown: boolean;
    label?: string;
    url?: string;
    icon?: string;
}

export interface SiteMenu {
    entries: MenuEntry[];
    /** The tabs of a phone's bottom bar, by id; `home` is one of them alone. */
    bar: string[];
}

export interface PageProps {
    name: string;
    /** Who the page was drawn for; null for a guest (lib/page-member.ts). */
    pageMember: number | null;
    auth: {
        user: AuthUser | null;
    };
    /** The site takes no write for now (App\Support\ReadOnlySite). */
    readOnly?: boolean;
    /** On the first page alone: a forgotten password would leave this member to whoever runs the server. */
    passwordUnprepared?: boolean;
    /** On every page: someone is setting this member's password with a helper's word, or has. */
    /** Where a forgotten password is set anew, for a member who never sees the login page (an access proxy signs them in). */
    /** The site leaves signing in to identity providers alone, so nothing speaks of a password. */
    externalOnly?: boolean;
    passwordRecovery?: string | null;
    passwordHelpNotice?: PasswordHelpNoticeProps | null;
    snsLogo: SnsLogo;
    /** Dependencies already resolved server-side. Hiding here is presentation only — a switched-off
     *  unit's rows never reach the payload. */
    enabledFeatures: Record<FeatureKey, boolean>;
    /** The server's `App\Support\ModernHome`: which of the two home pages `/` serves. */
    modernHome: ModernHomeId;
    /** Null for a guest. */
    menu?: SiteMenu | null;
    /** Set by the look editor's preview alone, where nothing can be pressed. */
    menuOpen?: boolean;
    /** The server's `App\Support\ModernGroupList`: what a row of the joined list opens. */
    groupList: ModernGroupListId;
    /** The member's autoplay switch; false for a guest. The OS reduced-motion preference is read on the client and wins. */
    autoplayAnimations: boolean;
    /** Whether the member is still to be told how a row's actions are reached; null for a guest. */
    rowActionsHint: 'shown' | 'dismissed' | null;
    imageUpload: ImageUploadPolicy;
    /** priv8: the groups a body's `#group name` may link to, longest name first; empty for a guest. */
    groupTags?: GroupTagGroup[];
    /** priv8: members an `@name` links to (GroupTags::members) */
    priv8MemberTags?: GroupTagGroup[];
    /** priv8: 名前の後ろに出すグループの絵文字。メンバーの id ごと（components/name-signs） */
    priv8NameSigns?: Record<number, { groupId: number; name: string; emoji: string }[]>;
    priv8Forms?: boolean;
    priv8Maps?: boolean;
    /** priv8: ランチランダマイザー（/lunch）をナビに出すか */
    priv8Lunch?: boolean;
    /** このサイトだけのアプリのうち、使い始めているものの kind（@/site/apps の quiet） */
    siteAppsInUse?: string[];
    /** priv8: ログインの画面に「Discord でログイン」を出すか（App\Features\Priv8DiscordLogin） */
    priv8DiscordLogin?: boolean;
    /** priv8: Discord から登録に来た人（登録の画面でパスワードを聞かず、名前を入れておく） */
    /** priv8: Flow で開けるチャンネル（入っているグループ）の id */
    priv8FlowGroupIds?: number[];
    priv8DiscordSignup?: { email: string; name: string } | null;
    /** priv8: Stock（/stock）をナビに出すか。ゲストには false。 */
    priv8Stock?: boolean;
    /** priv8: SNS とジェネリックアプリの融合（kit-fusion）。ゲストには false。 */
    priv8KitFusion?: boolean;
    /** priv8: ログインページの画像（manager-image）。ゲストだけ。無ければ null */
    priv8LoginPicture?: string | null;
    /** priv8: hide the timeline entry and the hub's topic/event tabs (config/priv8.php nav_trim) */
    priv8NavTrim?: boolean;
    /** priv8: サイドメニューから外す項目のリンク先（config/priv8.php nav_hidden） */
    priv8NavHidden?: string[];
    priv8BasicPages?: boolean;
    /** priv8: the operator's own nav categories (App\\Features\\Priv8Nav\\NavMenu) */
    priv8NavMenu?: import('@/lib/priv8-nav-menu').Priv8NavCategory[];
    unread: UnreadCounts | null;
    /** Raw HTML a package registered per shell position, non-empty entries only (docs/internals/layout-hooks.md). */
    layoutHooks: Record<string, string>;
    /** Null for a guest and while `groupTalk` is off. */
    talkNavRooms: TalkNavRooms | null;
    /** Null when push is unavailable here: a guest, or a site with no VAPID keypair. `paused` is the member's own switch. */
    push: { vapidPublicKey: string; login: string; paused: boolean } | null;
    flash: {
        status: string | null;
        error: string | null;
    };
    locale: string;
    /** Site timezone as an IANA name; every instant is displayed in it. */
    timezone: string;
    terms: Record<string, string>;
    [key: string]: unknown;
}

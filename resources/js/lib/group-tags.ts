/**
 * priv8: a body's `#group name` links to that group. The rules are App\Support\GroupTags's, with the
 * shared cases pinned on both sides (group-tags.test.ts, GroupTagsTest):
 *
 * - `#` or `＃` at the start of the text or right after whitespace
 * - followed by the longest group name that matches exactly (a tie goes to the lower id)
 * - a name ending in an ASCII word character does not match when one follows (`#ab` leaves `#abc` alone)
 */

/** A group a body may link to, as the server shares it (`groupTags`): longest name first, then lowest id. */
export interface GroupTagGroup {
    id: number;
    name: string;
    /** priv8: a member's own link (`@name`); groups have none */
    href?: string;
    /** priv8: '@' for a member (`@name`, priv8-mentions-everywhere); groups and pages are '#' */
    marker?: '@';
    /** priv8: このグループの以前の名前のとき、今の名前（GroupTags::formerNames）。候補には出さない */
    current?: string;
    /** priv8: 一覧に出さないグループ（Priv8GroupFlags の unlisted）。本文のリンクにはなるが、候補には出さない */
    unlisted?: true;
}

export type GroupTagSegment =
    | { type: 'text'; value: string }
    /** label: priv8: 書いた字（#dbk・#以前の名前）と違うときの、今の名前での見せ方（#DBK） */
    | { type: 'group'; groupId: number; value: string; href?: string; label?: string };

const SPACE = /^[\s\p{Z}]$/u;

/**
 * priv8: `#` は大文字・小文字と、空白・`-`・`_` の違いを無視して比べる（`#dbk`・`#road-to-2027` → DBK・Road to 2027、
 * 2026-12-18）。`@` の名前はそのまま。App\Support\GroupTags::sameName と同じ規則。
 */
function fold(char: string): string {
    return char === '-' || char === '_' ? ' ' : char.toLowerCase();
}

function sameChar(text: string, name: string, at: boolean): boolean {
    return at ? text === name : fold(text) === fold(name);
}
const WORD = /^[A-Za-z0-9_]$/;

export function isGroupTagMarker(char: string): boolean {
    return char === '#' || char === '＃';
}

/** The text split into plain runs and group tags, in order; with no groups it is one plain run. */
export function splitGroupTags(text: string, groups: GroupTagGroup[]): GroupTagSegment[] {
    if (groups.length === 0 || (!text.includes('#') && !text.includes('＃') && !text.includes('@') && !text.includes('＠'))) {
        return [{ type: 'text', value: text }];
    }

    // Code points, the unit the server counts in, so an astral emoji cannot shift a match.
    const chars = Array.from(text);
    const names = groups.map((group) => ({ id: group.id, href: group.href, at: group.marker === '@', current: group.current, name: group.name, chars: Array.from(group.name) }));
    const segments: GroupTagSegment[] = [];
    let plain = 0;

    for (let i = 0; i < chars.length; i += 1) {
        const at = chars[i] === '@' || chars[i] === '＠';
        if ((!at && !isGroupTagMarker(chars[i] ?? '')) || (i > 0 && !SPACE.test(chars[i - 1] ?? ''))) {
            continue;
        }

        for (const name of names) {
            if (name.at !== at) {
                continue;
            }
            const length = name.chars.length;
            if (length === 0 || i + 1 + length > chars.length || !name.chars.every((char, k) => sameChar(chars[i + 1 + k] ?? '', char, at))) {
                continue;
            }
            if (WORD.test(name.chars[length - 1] ?? '') && WORD.test(chars[i + 1 + length] ?? '')) {
                continue;
            }

            if (plain < i) {
                segments.push({ type: 'text', value: chars.slice(plain, i).join('') });
            }
            const value = chars.slice(i, i + 1 + length).join('');
            // priv8: グループは今の名前で出す（App\Support\GroupTags::ranges の label と同じ）
            const label = !at && name.href === undefined ? `${chars[i]}${name.current ?? name.name}` : value;
            segments.push({
                type: 'group',
                groupId: name.id,
                value,
                ...(name.href !== undefined ? { href: name.href } : {}),
                ...(label !== value ? { label } : {}),
            });
            i += length;
            plain = i + 1;
            break;
        }
    }

    if (plain < chars.length || segments.length === 0) {
        segments.push({ type: 'text', value: chars.slice(plain).join('') });
    }

    return segments;
}

/** The `#query` the caret sits in, as UTF-16 offsets: `start` is the marker, `end` is the caret. */
export interface GroupTagTrigger {
    start: number;
    end: number;
    query: string;
}

/** Past this a search term is no longer a name being typed (mention-draft's MAX_QUERY). */
const MAX_QUERY = 20;

/** The rows the composer's picker offers at most. */
export const MAX_GROUP_CANDIDATES = 8;

/**
 * The trigger the caret is inside, or null: a marker at the start or after whitespace, with no
 * whitespace between it and the caret — the same shape as an `@` trigger (mention-draft).
 */
export function detectGroupTagTrigger(value: string, caret: number): GroupTagTrigger | null {
    for (let i = caret - 1; i >= 0; i -= 1) {
        const char = value.charAt(i);
        if (/\s/u.test(char)) {
            return null;
        }
        if (!isGroupTagMarker(char)) {
            continue;
        }
        if (i > 0 && !/[\s\p{Z}]/u.test(value.charAt(i - 1))) {
            return null;
        }
        const query = value.slice(i + 1, caret);

        return Array.from(query).length > MAX_QUERY ? null : { start: i, end: caret, query };
    }

    return null;
}

/** Groups whose name contains the query, case-insensitively: names that start with it first, then by name. */
export function groupTagCandidates(groups: GroupTagGroup[], query: string): GroupTagGroup[] {
    // priv8: 照合と同じく、空白・`-`・`_` を同じとみなす（`#road-to` でも Road to 2027 が出る）
    const loose = (s: string): string => Array.from(s).map(fold).join('');
    const needle = loose(query);

    return groups
        .filter((group) => group.current === undefined && group.unlisted !== true)
        .map((group) => ({ group, at: loose(group.name).indexOf(needle) }))
        .filter((entry) => entry.at >= 0)
        .sort((a, b) => Number(a.at !== 0) - Number(b.at !== 0) || a.group.name.localeCompare(b.group.name) || a.group.id - b.group.id)
        .slice(0, MAX_GROUP_CANDIDATES)
        .map((entry) => entry.group);
}

/** The value with the trigger replaced by `#name `; the space ends the trigger, as a mention pick does. */
export function applyGroupTagPick(value: string, trigger: GroupTagTrigger, group: GroupTagGroup): { value: string; caret: number } {
    const tag = `${value.charAt(trigger.start)}${group.name} `;

    return { value: value.slice(0, trigger.start) + tag + value.slice(trigger.end), caret: trigger.start + tag.length };
}

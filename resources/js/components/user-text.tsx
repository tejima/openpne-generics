import { GroupTagText } from '@/components/group-tag-text';
import { BodyUrlLink } from '@/components/priv8-body-url-link';
import { linkify } from '@/lib/linkify';

/**
 * Matches the Classic <x-user-text> / App\Support\BodyText output. The parent element supplies
 * `whitespace-pre-wrap`, so newlines render as line breaks.
 */
export function UserText({ text }: { text: string | null | undefined }) {
    return (
        <>
            {linkify(text).map((segment, i) =>
                segment.type === 'url' ? (
                    // Always underlined, not hover-only: these sit inline in body prose, where a
                    // color-only link fails WCAG 1.4.1 (axe link-in-text-block).
                    // priv8: a link to one of our forms, maps or pages shows as a card (BodyUrlLink).
                    <BodyUrlLink key={i} href={segment.href} className="break-all text-link underline">
                        {segment.visible}
                    </BodyUrlLink>
                ) : (
                    // priv8: the text between URLs may carry `#group name` links.
                    <GroupTagText key={i} text={segment.value} />
                ),
            )}
        </>
    );
}

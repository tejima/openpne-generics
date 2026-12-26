import type { ReactNode } from 'react';
import { BodyLink } from '@/components/body-link';
import { FormLinkCard, useFormLinkId } from '@/components/priv8-form-link-card';
import { KitLinkCard, useKitLink } from '@/components/priv8-kit-card';
import { MapLinkCard, useMapLinkRef } from '@/components/priv8-map-link-card';

/** プレーンの本文（UserText）の URL 一つ。自分のサイトの物を指すリンクはカードにする */
export function BodyUrlLink({ href, className, children }: { href: string; className?: string; children: ReactNode }) {
    // priv8: ジェネリック機能のリンクは共通のカードに（kit-fusion、既定オフ）
    const kitLink = useKitLink(href);
    // priv8: マップのリンクはカードに（map-sns-place-link）
    const mapRef = useMapLinkRef(href);
    const formId = useFormLinkId(href);
    if (kitLink !== null) {
        return (
            <KitLinkCard href={href} link={kitLink}>
                {children}
            </KitLinkCard>
        );
    }
    if (mapRef !== null) {
        return (
            <MapLinkCard href={href} mapRef={mapRef}>
                {children}
            </MapLinkCard>
        );
    }

    // priv8: アンケートのリンクもカードに（form-sns-card）
    if (formId !== null) {
        return (
            <FormLinkCard href={href} formId={formId}>
                {children}
            </FormLinkCard>
        );
    }

    return (
        <BodyLink href={href} className={className}>
            {children}
        </BodyLink>
    );
}

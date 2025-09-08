import type { ImgHTMLAttributes } from 'react';

/**
 * The Anagami mark, used wherever the brand appears as a single glyph.
 *
 * The mark is a raster asset because its gradient does not reduce cleanly to
 * flat vector paths; it is served at 512px and scaled down by CSS.
 */
export default function AppLogoIcon({
    className,
    ...props
}: ImgHTMLAttributes<HTMLImageElement>) {
    return (
        <img
            src="/images/mark-512.png"
            alt=""
            aria-hidden="true"
            className={className}
            {...props}
        />
    );
}

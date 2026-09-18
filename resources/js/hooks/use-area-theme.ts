import { useEffect } from 'react';
import { useAreas } from '@/lib/navigation';

/**
 * Paints the sidebar in the colour of the area you are in.
 *
 * The areas share nearly every screen and differ entirely in what may be done
 * there, so the answer to "as what am I acting" should not have to be read.
 * The palettes live in resources/css/app.css.
 *
 * The attribute goes on the root element, beside the light/dark class, rather
 * than on the sidebar itself: on a phone the sidebar is drawn in a portal
 * outside the app tree, where a variable set on an ancestor would not reach.
 */
export function useAreaTheme(): void {
    const { current } = useAreas();
    const area = current?.key ?? null;

    useEffect(() => {
        if (area === null) {
            delete document.documentElement.dataset.area;

            return;
        }

        document.documentElement.dataset.area = area;
    }, [area]);
}

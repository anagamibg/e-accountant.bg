import { useEffect, useRef, useState, type ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * Fades a section in the first time it comes into view.
 *
 * One observer per section and nothing on scroll, so the page stays still
 * while it is read. Anyone who has asked their system for less motion gets
 * the content outright — the CSS below the component drops the transform.
 */
export function Reveal({
    children,
    delay = 0,
    className,
    id,
}: {
    children: ReactNode;
    delay?: number;
    className?: string;
    id?: string;
}) {
    const ref = useRef<HTMLDivElement>(null);
    const [shown, setShown] = useState(false);

    useEffect(() => {
        const element = ref.current;

        if (!element || typeof IntersectionObserver === 'undefined') {
            setShown(true);

            return;
        }

        const observer = new IntersectionObserver(
            (entries) => {
                if (entries.some((entry) => entry.isIntersecting)) {
                    setShown(true);
                    observer.disconnect();
                }
            },
            { rootMargin: '0px 0px -12% 0px' },
        );

        observer.observe(element);

        return () => observer.disconnect();
    }, []);

    return (
        <div
            id={id}
            ref={ref}
            data-shown={shown ? 'true' : 'false'}
            style={{ transitionDelay: `${delay}ms` }}
            className={cn('reveal', className)}
        >
            {children}
        </div>
    );
}

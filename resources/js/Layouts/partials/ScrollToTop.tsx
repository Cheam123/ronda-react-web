import clsx from 'clsx';
import { useEffect, useState } from 'react';
import { scrollBehaviour } from '@/lib/focus';

/**
 * Bottom-right button that appears once the page is scrolled a screen down,
 * where getting back up is real work. It hides again near the foot of the page,
 * where most forms keep their Save, Next or Submit, so it never covers them.
 */
export default function ScrollToTop() {
    const [visible, setVisible] = useState(false);

    useEffect(() => {
        const onScroll = () => {
            const scrolled = window.scrollY;
            const fromFoot = document.documentElement.scrollHeight - (scrolled + window.innerHeight);
            setVisible(scrolled > window.innerHeight * 0.75 && fromFoot > 96);
        };
        onScroll();
        window.addEventListener('scroll', onScroll, { passive: true });
        return () => window.removeEventListener('scroll', onScroll);
    }, []);

    return (
        <button
            type="button"
            className={clsx('scroll-to-top', visible && 'visible')}
            aria-label="Back to top"
            onClick={() => window.scrollTo({ top: 0, behavior: scrollBehaviour() })}
        >
            <i className="mdi mdi-arrow-up" aria-hidden="true" />
        </button>
    );
}

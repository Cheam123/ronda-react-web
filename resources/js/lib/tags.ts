import clsx from 'clsx';

/** The .rd-tag colours (resources/scss/ronda/_surface.scss). */
export type TagHue = 'blue' | 'indigo' | 'violet' | 'pink' | 'orange' | 'teal' | 'green' | 'slate';

/** The class list for a tag of the given hue (grey without one). */
export function tagClass(hue: TagHue | null): string {
    return clsx('rd-tag', hue && `rd-tag--${hue}`);
}

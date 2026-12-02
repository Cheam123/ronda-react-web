import { useState, type ImgHTMLAttributes } from 'react';

interface ThumbImageProps extends Omit<ImgHTMLAttributes<HTMLImageElement>, 'src'> {
    /** The full image: shown when there is no thumbnail, or it fails to load. */
    src: string;
    /** The small preview the ronda-thumbnails Lambda makes, when there is one. */
    thumb?: string | null;
}

/**
 * A gallery preview: the thumbnail when there is one, else the full image.
 *
 * A thumbnail is made a second or two after the upload, and none exist for
 * photos from before the Lambda, so a failed load falls back to the full image.
 * Opening or zooming should still use the full `src`.
 */
export default function ThumbImage({ src, thumb, onError, ...props }: ThumbImageProps) {
    const [failed, setFailed] = useState<string | null>(null);
    const useThumb = !!thumb && failed !== thumb;

    return (
        <img
            {...props}
            src={useThumb ? thumb : src}
            onError={(event) => {
                if (useThumb) setFailed(thumb);
                else onError?.(event);
            }}
        />
    );
}

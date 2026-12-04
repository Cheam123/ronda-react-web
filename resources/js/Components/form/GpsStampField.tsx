import clsx from 'clsx';
import { useCallback, useEffect, useRef, useState } from 'react';
import { formatDate } from '@/lib/dates';
import { confirm } from '@/lib/dialogs';
import { captureGpsStamp, mapsUrl, parseGpsStamp, roughFix } from '@/lib/geolocation';

interface GpsStampFieldProps {
    /** The stamp as a JSON string ('' when there is none). */
    value: string;
    onChange: (value: string) => void;
    readOnly?: boolean;
    /** Stamp as soon as the field appears instead of waiting for the button. */
    autoCapture?: boolean;
}

/**
 * A "Stamp where I am now" field: it records where this device is, so it is
 * only right when used at the place itself. In auto mode it captures once
 * when it mounts; a failed auto capture is not retried on its own, the
 * button offers "Retry". Replacing the stamp it opened with asks first.
 */
export default function GpsStampField({ value, onChange, readOnly = false, autoCapture = false }: GpsStampFieldProps) {
    const stamp = parseGpsStamp(value);
    const rough = roughFix(stamp);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const autoTried = useRef(false);
    // The saved stamp, as the field opened with it.
    const saved = useRef(value);

    const capture = useCallback(async () => {
        setBusy(true);
        setError(null);
        try {
            onChange(JSON.stringify(await captureGpsStamp()));
        } catch (reason) {
            // A failed recapture keeps the previous stamp; only the status changes.
            setError(reason instanceof Error ? reason.message : String(reason));
        } finally {
            setBusy(false);
        }
    }, [onChange]);

    useEffect(() => {
        if (autoCapture && !readOnly && !value && !autoTried.current) {
            autoTried.current = true;
            void capture();
        }
    }, [autoCapture, readOnly, value, capture]);

    const stampNow = async () => {
        // A stamp taken away from the place records the wrong spot, and
        // replacing the saved one can't be undone once the form is saved.
        if (stamp && value === saved.current) {
            const replace = await confirm({
                title: 'Replace the saved location?',
                text: 'The new stamp is where this device is right now. Only replace it while you are at the place itself.',
                confirmText: 'Replace it',
                icon: 'warning',
            });
            if (!replace) return;
        }
        void capture();
    };

    const buttonLabel = stamp ? 'Stamp again' : error ? 'Retry' : 'Stamp where I am now';
    const details = stamp
        ? [
              typeof stamp.accuracy === 'number' ? `±${Math.round(stamp.accuracy)} m` : null,
              stamp.captured_at ? `stamped ${formatDate(stamp.captured_at)}` : null,
          ].filter(Boolean)
        : [];

    return (
        <div className="gps-field">
            <div className="gps-field__card">
                <span className={clsx('gps-field__icon', stamp && 'is-stamped')} aria-hidden="true">
                    <i className={stamp ? 'mdi mdi-map-marker-outline' : 'mdi mdi-map-marker-off-outline'} />
                </span>
                <span className="gps-field__text">
                    {stamp ? (
                        <>
                            <span className="gps-field__coords">
                                {stamp.lat.toFixed(6)}, {stamp.lng.toFixed(6)}
                            </span>
                            <span className="gps-field__meta">
                                {details.join(' · ')}
                                {details.length > 0 && ' · '}
                                <a href={mapsUrl(stamp)} target="_blank" rel="noopener noreferrer">
                                    Open in Maps
                                </a>
                            </span>
                        </>
                    ) : (
                        <span className="gps-field__empty">Location not stamped yet.</span>
                    )}
                </span>
                {!readOnly && (
                    <button type="button" className="rd-btn" onClick={stampNow} disabled={busy}>
                        <i className="mdi mdi-crosshairs-gps" aria-hidden="true" />
                        {busy ? 'Stamping…' : buttonLabel}
                    </button>
                )}
            </div>
            {rough !== null && (
                <RoughFixNote metres={rough} advice={readOnly ? null : 'Stamp again outdoors, at the place.'} />
            )}
            {error && (
                <span className="rd-field__error" role="alert">
                    <i className="mdi mdi-alert-circle-outline" aria-hidden="true" />
                    {error}
                </span>
            )}
        </div>
    );
}

/** A warning that a location fix is too rough to trust, with what to do about it. */
export function RoughFixNote({ metres, advice }: { metres: number; advice: string | null }) {
    return (
        <p className="rd-notice mb-0" role="status">
            <i className="mdi mdi-alert-outline" aria-hidden="true" />
            <span>
                Rough fix, ±{metres} m. A fix this loose is usually a Wi-Fi or office guess, not the spot itself.
                {advice && ` ${advice}`}
            </span>
        </p>
    );
}

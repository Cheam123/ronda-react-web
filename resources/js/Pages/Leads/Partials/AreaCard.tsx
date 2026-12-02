import { useState } from 'react';
import { writtenWhen } from '@/lib/assistant';
import { formatDistance, pluralize } from '@/lib/format';
import { errorMessage, postJson } from '@/lib/http';
import type { ApiEnvelope } from '@/types';
import type { AreaProfile, AreaTypeShown } from '@/types/leads';

/** Whether "Scan surroundings" can run: a live lookup is set up, and the outlet has a pin. */
export interface AreaScanState {
    available: boolean;
    located: boolean;
}

function sourceNote(area: AreaProfile): string {
    switch (area.source) {
        case 'amazon':
            return `Places within ${formatDistance(area.radius ?? 1000)} come from Amazon Location Service (GrabMaps data). Closer places count more.`;
        case 'seeded':
            return "Nearby places come from a seeded list for the Klang Valley, not a live lookup, so their distances aren't known and each counts the same.";
        default:
            return 'Nothing is known about this location yet. Stamping the location on site can help.';
    }
}

/** "3 places, the nearest 400 m away" */
function evidence(count: number, nearest: number | null): string {
    const places = pluralize(count, 'place');
    return nearest === null ? places : `${places}, the nearest ${formatDistance(nearest)} away`;
}

const NOT_KNOWN = <span className="rd-muted">Not known</span>;

/** How strongly a kind of area shows: a chip with words, never colour alone. */
function Level({ type }: { type: AreaTypeShown }) {
    return type.level === 'present' ? (
        <span className="rd-chip rd-chip--good">Present</span>
    ) : (
        <span className="rd-chip">Some presence</span>
    );
}

interface AreaCardProps {
    leadId: number;
    area: AreaProfile | null;
    scan: AreaScanState;
}

/** What is known about where an outlet trades, and who it serves. */
export default function AreaCard({ leadId, area: initial, scan }: AreaCardProps) {
    const [area, setArea] = useState(initial);
    const [scanning, setScanning] = useState(false);
    // What the last scan found; `live` is false when the seeded list stood in for Amazon.
    const [done, setDone] = useState<{ message: string; live: boolean } | null>(null);
    const [error, setError] = useState<string | null>(null);

    const customers = area?.customer_groups ?? [];
    const types = area?.types ?? [];
    const places = area?.places ?? [];

    // Looks up what is around the pin again, on Amazon Location, only when asked.
    const rescan = async () => {
        setScanning(true);
        setDone(null);
        setError(null);
        try {
            const response = await postJson<ApiEnvelope<{ area: AreaProfile | null }>>(route('lead.areaScan', leadId));
            const scanned = response.data?.area ?? null;
            setArea(scanned);
            setDone({ message: response.message ?? 'Scanned.', live: scanned?.source === 'amazon' });
        } catch (caught) {
            setError(errorMessage(caught, 'The scan did not finish. Please try again.'));
        } finally {
            setScanning(false);
        }
    };

    return (
        <section className="rd-panel lead-card" aria-busy={scanning}>
            <div className="lead-card__head">
                <h2 className="rd-panel__title">Area</h2>
                {area?.mixed_use && <span className="rd-chip rd-chip--brand">Mixed-use</span>}
            </div>
            {area === null ? (
                <p className="rd-muted mb-0">
                    Not looked at yet. It fills in after the outlet&apos;s location is saved.
                </p>
            ) : (
                <>
                    <dl className="rd-facts">
                        <dt>Around it</dt>
                        <dd>
                            {types.length > 0 ? (
                                <ul className="area-types">
                                    {types.map((type) => (
                                        <li key={type.kind} className="area-types__row">
                                            <span className="area-types__name">{type.label}</span>
                                            <Level type={type} />
                                            <span className="area-types__meta">
                                                {type.customers} &middot; {evidence(type.count, type.nearest)}
                                            </span>
                                            {type.note && <span className="area-types__note">{type.note}</span>}
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                NOT_KNOWN
                            )}
                        </dd>
                        <dt>Cafés and restaurants</dt>
                        <dd>
                            {area.competitors && area.competitors.count > 0
                                ? `${evidence(area.competitors.count, area.competitors.nearest)}. They're competition, not customers.`
                                : area.source === 'amazon'
                                  ? 'None mapped nearby.'
                                  : NOT_KNOWN}
                        </dd>
                        <dt>Customers</dt>
                        <dd>
                            {customers.length > 0 ? (
                                <>
                                    <span className="lead-reasons">
                                        {customers.map((group) => (
                                            <span key={group} className="rd-chip">
                                                {group}
                                            </span>
                                        ))}
                                    </span>
                                    <span className="lead-profile__note d-block mt-1">
                                        {area.customers_from === 'rep'
                                            ? "The rep's answer on the outlet form."
                                            : 'From what is around it. The rep can name the main customers on the outlet form.'}
                                    </span>
                                </>
                            ) : (
                                NOT_KNOWN
                            )}
                        </dd>
                    </dl>
                    {places.length > 0 && (
                        <details className="area-places">
                            <summary>Nearest places ({places.length})</summary>
                            <ul>
                                {places.map((place, index) => (
                                    <li key={`${place.label}-${place.name ?? ''}-${index}`}>
                                        <span className="area-places__what">
                                            {place.label}
                                            {place.name && <span className="rd-muted"> &middot; {place.name}</span>}
                                        </span>
                                        {place.distance !== null && (
                                            <span className="area-places__far">{formatDistance(place.distance)}</span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </details>
                    )}
                    <p className="lead-profile__note">
                        {sourceNote(area)} Last looked up {writtenWhen(area.profiled_at)}.
                    </p>
                </>
            )}
            {scan.available && (
                <div className="area-scan">
                    <button
                        type="button"
                        className="rd-btn"
                        onClick={rescan}
                        disabled={scanning || !scan.located}
                        aria-describedby={scan.located ? undefined : 'area-scan-hint'}
                    >
                        <i className={`mdi ${scanning ? 'mdi-loading mdi-spin' : 'mdi-radar'}`} aria-hidden="true" />
                        {scanning ? 'Scanning…' : 'Scan surroundings'}
                    </button>
                    {!scan.located && (
                        <p id="area-scan-hint" className="area-scan__hint">
                            Stamp or pick the outlet&apos;s location first.
                        </p>
                    )}
                    {done && !scanning && (
                        <p className={done.live ? 'area-scan__done' : 'area-scan__fallback'} role="status">
                            <i
                                className={`mdi ${done.live ? 'mdi-check-circle-outline' : 'mdi-information-outline'}`}
                                aria-hidden="true"
                            />
                            {done.message}
                        </p>
                    )}
                    {error && (
                        <p className="rd-field__error area-scan__error" role="alert">
                            <i className="mdi mdi-alert-circle-outline" aria-hidden="true" />
                            {error}
                        </p>
                    )}
                </div>
            )}
        </section>
    );
}

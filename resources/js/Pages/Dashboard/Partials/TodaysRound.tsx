import { Link } from '@inertiajs/react';
import clsx from 'clsx';
import { useState } from 'react';
import Initials from '@/Components/surface/Initials';
import { areaHue, tagClass } from '@/lib/tags';
import type { RoundStop, TodaysRound as Round } from '../types';

/** Outlets shown before "Show all". */
const SHOWN = 8;

interface TodaysRoundProps {
    round: Round;
    /** Record order is offered on each outlet still to visit. */
    canOrder: boolean;
    className?: string;
}

/** "Overdue since 2 Dec · Last order 15 Nov" */
function whenLine(stop: RoundStop): string {
    const due = stop.visited
        ? 'Visited today'
        : stop.overdue
          ? `Overdue since ${stop.due_label}`
          : 'Follow-up due today';
    const order = stop.last_order_label ? `Last order ${stop.last_order_label}` : 'No orders yet';

    return `${due} · ${order}`;
}

/**
 * A field rep's round: the outlets whose last visit report set a follow-up
 * for today or earlier, each with what to do there and one product suggestion to
 * pitch. Worked out from the reports; visited ones drop to the end.
 */
export default function TodaysRound({ round, canOrder, className }: TodaysRoundProps) {
    const [all, setAll] = useState(false);
    const stops = all ? round.outlets : round.outlets.slice(0, SHOWN);
    const hidden = round.outlets.length - stops.length;

    return (
        <section className={clsx('rd-panel dash-round', className)} aria-labelledby="round-title">
            <div className="rd-panel__head">
                <div>
                    <h2 id="round-title" className="rd-panel__title">
                        Today&apos;s round
                    </h2>
                    <p className="rd-panel__sub">Your outlets whose last visit set a follow-up for today or earlier.</p>
                </div>
                {round.total > 0 && (
                    <span className={clsx('rd-chip', round.visited === round.total && 'rd-chip--good')}>
                        {round.visited} of {round.total} visited
                    </span>
                )}
            </div>

            {round.total === 0 ? (
                <p className="rd-empty">
                    <i className="mdi mdi-map-marker-check-outline" aria-hidden="true" />
                    {!round.has_reports ? (
                        'Your round comes from the next-visit date on your visit reports.'
                    ) : round.next ? (
                        <span>
                            No follow-ups due today. Next:{' '}
                            <Link href={route('lead.view', round.next.lead_id)}>{round.next.name}</Link> on{' '}
                            {round.next.date_label}.
                        </span>
                    ) : (
                        'No follow-ups due today.'
                    )}
                </p>
            ) : (
                <ul className="dash-round__list">
                    {stops.map((stop) => (
                        <li key={stop.lead_id} className={clsx('dash-round__stop', stop.visited && 'is-visited')}>
                            <Initials name={stop.name} colorKey={stop.lead_id} size="md" />
                            <div className="dash-round__body">
                                <div className="dash-round__title">
                                    <Link href={route('lead.view', stop.lead_id)} className="dash-round__name">
                                        {stop.name}
                                    </Link>
                                    {stop.area && (
                                        <span className={tagClass(areaHue(stop.area.id))}>{stop.area.label}</span>
                                    )}
                                </div>
                                <span
                                    className={clsx(
                                        'dash-round__when',
                                        stop.overdue && !stop.visited && 'is-overdue',
                                        stop.visited && 'is-visited',
                                    )}
                                >
                                    {stop.visited && <i className="mdi mdi-check" aria-hidden="true" />}
                                    {whenLine(stop)}
                                </span>
                                {stop.plan && !stop.visited && <p className="dash-round__plan">{stop.plan}</p>}
                                {stop.idea && (
                                    <p className="dash-round__idea">
                                        <i className="mdi mdi-lightbulb-outline" aria-hidden="true" />
                                        <span>
                                            <Link href={route('lead.view', { id: stop.lead_id, tab: 'suggestions' })}>
                                                {stop.idea.name}
                                            </Link>
                                            {stop.idea.reason && (
                                                <span className="rd-muted"> · {stop.idea.reason}</span>
                                            )}
                                        </span>
                                    </p>
                                )}
                            </div>
                            {!stop.visited && canOrder && (
                                <Link
                                    href={route('lead.orders.create', stop.lead_id)}
                                    className="rd-btn rd-btn--sm dash-round__action"
                                    aria-label={`Record an order for ${stop.name}`}
                                >
                                    <i className="mdi mdi-cart-plus" aria-hidden="true" />
                                    Record order
                                </Link>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {hidden > 0 && (
                <button
                    type="button"
                    className="rd-btn rd-btn--sm rd-btn--quiet align-self-start"
                    onClick={() => setAll(true)}
                >
                    Show all {round.total}
                </button>
            )}
        </section>
    );
}

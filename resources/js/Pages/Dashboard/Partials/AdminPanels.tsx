import Initials from '@/Components/surface/Initials';
import { formatMoney } from '@/lib/format';
import type { AdminSummary } from '../types';

/** The admin dashboard's activity feed. */

const KIND_ICONS: Record<AdminSummary['activity'][number]['kind'], string> = {
    order: 'mdi-receipt',
    visit: 'mdi-map-marker-outline',
    form: 'mdi-file-document-outline',
    task: 'mdi-check',
};

export function ActivityFeed({ activity, currency }: { activity: AdminSummary['activity']; currency: string }) {
    return (
        <section className="rd-panel rd-span-5" aria-labelledby="activity-title">
            <div className="rd-panel__head">
                <h2 id="activity-title" className="rd-panel__title">
                    Recent activity
                </h2>
                <span className="rd-panel__sub">Orders, visits, forms and finished tasks</span>
            </div>
            {activity.length === 0 ? (
                <p className="rd-muted">Nothing has happened yet.</p>
            ) : (
                <ul className="rd-rows dash-feed">
                    {activity.map((event, index) => (
                        <li key={`${event.at}-${index}`}>
                            <span className="dash-feed__when">{event.when}</span>
                            {event.who ? (
                                <Initials name={event.who} />
                            ) : (
                                <span className="rd-icon dash-feed__icon" aria-hidden="true">
                                    <i className={`mdi ${KIND_ICONS[event.kind]}`} />
                                </span>
                            )}
                            <span className="dash-feed__what">
                                <strong className="fw-semibold">{event.who ?? 'Someone'}</strong> {event.what}
                            </span>
                            <span className="dash-feed__amount">
                                {event.amount !== null && `${currency} ${formatMoney(event.amount)}`}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

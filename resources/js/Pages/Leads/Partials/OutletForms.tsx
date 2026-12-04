import { Link } from '@inertiajs/react';
import Dropdown from 'react-bootstrap/Dropdown';
import StatusBadge from '@/Components/forms/StatusBadge';

/** A record about this outlet (RecordRowResource). */
export interface OutletRecord {
    id: number;
    reference: string;
    title: string;
    form_name: string;
    submitted_by: string;
    created_at: string | null;
    closed: boolean;
    status: string;
}

interface OutletFormsProps {
    leadId: number;
    records: OutletRecord[];
    /** Forms whose records are about an outlet, that the user may fill in. */
    forms: { id: number; name: string }[];
}

/**
 * The outlet page's Forms tab: records filed about this outlet, newest
 * first, and "Fill a form" to start one with the outlet already chosen.
 */
export default function OutletForms({ leadId, records, forms }: OutletFormsProps) {
    return (
        <div className="lead-forms">
            {forms.length > 0 && (
                <div className="lead-forms__bar">
                    <span className="lead-activity__note">Records filed about this outlet, newest first.</span>
                    <Dropdown align="end">
                        <Dropdown.Toggle as="button" type="button" bsPrefix="rd-btn rd-btn--sm">
                            <i className="mdi mdi-file-document-edit-outline" aria-hidden="true" />
                            Fill a form
                            <i className="mdi mdi-chevron-down" aria-hidden="true" />
                        </Dropdown.Toggle>
                        <Dropdown.Menu className="rd-menu">
                            {forms.map((form) => (
                                <Link
                                    key={form.id}
                                    href={route('form.fill', { id: form.id, lead: leadId })}
                                    className="dropdown-item"
                                >
                                    {form.name}
                                </Link>
                            ))}
                        </Dropdown.Menu>
                    </Dropdown>
                </div>
            )}

            {records.length === 0 ? (
                <p className="lead-activity__empty">
                    No records about this outlet yet.
                    {forms.length > 0 ? ' Start one with Fill a form.' : ''}
                </p>
            ) : (
                <div className="rd-scroll">
                    <table className="rd-table rd-table--stack lead-activity__table lead-forms__table">
                        <thead>
                            <tr>
                                <th scope="col">Record</th>
                                <th scope="col">Form</th>
                                <th scope="col">Status</th>
                                <th scope="col">Submitted</th>
                            </tr>
                        </thead>
                        <tbody>
                            {records.map((record) => (
                                <tr key={record.id}>
                                    <td className="rd-cell-main">
                                        <span className="lead-activity__stack lead-activity__stack--tight">
                                            <Link
                                                href={route('form.records.show', record.id)}
                                                className="lead-activity__strong"
                                            >
                                                {record.title}
                                            </Link>
                                            <span className="rd-mono lead-activity__note">{record.reference}</span>
                                        </span>
                                    </td>
                                    <td data-label="Form">{record.form_name}</td>
                                    <td data-label="Status">
                                        <StatusBadge status={record.closed ? 'closed' : record.status} />
                                    </td>
                                    <td data-label="Submitted">
                                        <span className="lead-activity__stack lead-activity__stack--tight">
                                            <span>{record.created_at ?? '—'}</span>
                                            <span className="lead-activity__note">{record.submitted_by}</span>
                                        </span>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}

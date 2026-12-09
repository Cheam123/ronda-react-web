import clsx from 'clsx';
import { useId, useState } from 'react';
import type { FeedbackStatus } from '@/types/leads';

const ICONS: Record<FeedbackStatus, string> = {
    interested: 'mdi-thumb-up-outline',
    not_interested: 'mdi-close',
    not_applicable: 'mdi-cancel',
    already_using: 'mdi-swap-horizontal',
    follow_up: 'mdi-clock-outline',
};

/** Shorter labels for the buttons; the full answer is the button's name. */
const SHORT: Record<FeedbackStatus, string> = {
    interested: 'Interested',
    not_interested: 'Not interested',
    not_applicable: 'Not applicable',
    already_using: 'Already using',
    follow_up: 'Follow up',
};

/** What happened with one product suggestion. A second tap on the chosen one takes it back. */
export function OutcomeButtons({
    name,
    statuses,
    status,
    busy,
    onPick,
}: {
    name: string;
    /** The answers a rep can give, as the server names them. */
    statuses: Record<FeedbackStatus, string>;
    status: FeedbackStatus | null | undefined;
    busy: boolean;
    onPick: (status: FeedbackStatus | 'cleared') => void;
}) {
    return (
        <span className="lead-outcome" role="group" aria-label={`What happened with ${name}`}>
            {(Object.keys(statuses) as FeedbackStatus[]).map((key) => {
                const chosen = status === key;

                return (
                    <button
                        key={key}
                        type="button"
                        className={clsx('lead-outcome__btn', chosen && `is-${key}`)}
                        aria-pressed={chosen}
                        aria-label={statuses[key]}
                        title={statuses[key]}
                        disabled={busy}
                        onClick={() => onPick(chosen ? 'cleared' : key)}
                    >
                        <i className={`mdi ${ICONS[key] ?? 'mdi-circle-outline'}`} aria-hidden="true" />
                        {SHORT[key] ?? statuses[key]}
                    </button>
                );
            })}
        </span>
    );
}

/**
 * Why the customer wasn't interested, once they aren't: optional, one tap. The
 * reasons show whether the price, demand or a supplier was the problem, on
 * Admin > Product suggestions.
 */
export function NotInterestedReasons({
    name,
    reasons,
    value,
    busy,
    onPick,
}: {
    name: string;
    reasons: Record<string, string>;
    value: string | null | undefined;
    busy: boolean;
    onPick: (reason: string) => void;
}) {
    return (
        <div className="drink-reason" role="group" aria-label={`Why they weren't interested in ${name}`}>
            <span className="drink-reason__label">Why? Optional.</span>
            {Object.entries(reasons).map(([key, label]) => (
                <button
                    key={key}
                    type="button"
                    className="rd-choice rd-choice--sm"
                    aria-pressed={value === key}
                    disabled={busy}
                    onClick={() => onPick(key)}
                >
                    {label}
                </button>
            ))}
        </div>
    );
}

/** An optional note on the answer: what the owner said, in the rep's words. */
export function AnswerNote({
    name,
    note,
    busy,
    onSave,
}: {
    name: string;
    note: string | null | undefined;
    busy: boolean;
    onSave: (note: string) => void;
}) {
    const id = useId();
    const [open, setOpen] = useState(false);
    const [text, setText] = useState(note ?? '');

    if (!open) {
        return (
            <div className="suggestion-note">
                {note && <p className="suggestion-note__text">&ldquo;{note}&rdquo;</p>}
                <button type="button" className="suggestion-reasons__more" onClick={() => setOpen(true)}>
                    {note ? 'Change the note' : 'Add a note'}
                </button>
            </div>
        );
    }

    return (
        <div className="suggestion-note">
            <label className="drink-reason__label" htmlFor={id}>
                Note on {name}. Optional.
            </label>
            <textarea
                id={id}
                className="rd-input"
                rows={2}
                maxLength={500}
                value={text}
                placeholder="What the owner said"
                onChange={(event) => setText(event.target.value)}
            />
            <div className="d-flex gap-2">
                <button
                    type="button"
                    className="rd-btn rd-btn--sm rd-btn--primary"
                    disabled={busy}
                    onClick={() => {
                        onSave(text.trim());
                        setOpen(false);
                    }}
                >
                    Save note
                </button>
                <button type="button" className="rd-btn rd-btn--sm" disabled={busy} onClick={() => setOpen(false)}>
                    Cancel
                </button>
            </div>
        </div>
    );
}

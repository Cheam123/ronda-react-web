import type { Answers } from '@/types/forms';
import { formatDayMonth, formatTime } from '@/lib/dates';

/** Answers to a form not yet submitted, kept in this browser (files are not). */
export interface FormDraft {
    answers: Answers;
    title: string;
    parent: string;
    /** The outlet chosen, on a form whose records are about one (older drafts have none). */
    lead?: string;
    /** When it was last written (ms since the epoch). */
    savedAt: number;
}

/** Drafts older than this are dropped rather than offered. */
const KEEP_FOR = 7 * 24 * 60 * 60 * 1000;

/** The storage key of one person's draft of one form. */
export const draftKey = (userId: number, formId: number) => `ronda-form-draft-${userId}-${formId}`;

export function readDraft(key: string): FormDraft | null {
    try {
        const draft = JSON.parse(localStorage.getItem(key) ?? 'null') as FormDraft | null;
        if (!draft || typeof draft.savedAt !== 'number' || Date.now() - draft.savedAt > KEEP_FOR) {
            return null;
        }
        return draft;
    } catch {
        return null;
    }
}

export function writeDraft(key: string, draft: FormDraft) {
    try {
        localStorage.setItem(key, JSON.stringify(draft));
    } catch {
        // Storage blocked or full: the form still works, it just isn't kept.
    }
}

export function clearDraft(key: string) {
    try {
        localStorage.removeItem(key);
    } catch {
        // Nothing was kept.
    }
}

/** "10:42 AM", or "23 Oct, 10:42 AM" for an earlier day. */
export function draftTime(savedAt: number): string {
    const saved = new Date(savedAt);
    const time = formatTime(saved);
    return saved.toDateString() === new Date().toDateString() ? time : `${formatDayMonth(saved)}, ${time}`;
}

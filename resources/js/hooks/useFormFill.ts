import { useCallback, useMemo, useState } from 'react';
import { isEmptyValue, resolveVisibility } from '@/lib/forms/conditions';
import { answerProblem, isField } from '@/lib/forms/schema';
import type { AnswerValue, Answers, FieldElement, FormSchema } from '@/types/forms';

/** What a file field answers while new files wait to be posted with the form. */
const FILES_ATTACHED = '__files_attached__';

interface UseFormFillOptions {
    /** The whole form, for conditions. */
    schema: FormSchema;
    /** Saved or prefilled answers, by element id. */
    initial: Answers;
    /** Fields a later Handler step owns: never shown or collected here. */
    deferredIds?: string[];
    /** Only these fields are collected (a Handler's section); all when omitted. */
    scopeIds?: string[];
    /** The answers an edit starts from: one left unchanged skips the format checks. */
    saved?: Answers;
}

export interface FilledEntry {
    id: string;
    type: string;
    label: string;
    value: AnswerValue;
    hidden: boolean;
}

/**
 * State for filling a form: answers, picked attachments, live conditional
 * visibility, and the same checks the old pages ran before posting. The
 * server validates again; this only saves a round trip.
 */
export function useFormFill({ schema, initial, deferredIds = [], scopeIds, saved }: UseFormFillOptions) {
    const [answers, setAnswers] = useState<Answers>(initial);
    const [files, setFileMap] = useState<Record<string, File[]>>({});
    const [errors, setErrors] = useState<Record<string, string>>({});

    const fields = useMemo(
        () => schema.elements.filter(isField).filter((element) => !scopeIds || scopeIds.includes(element.id)),
        [schema, scopeIds],
    );

    /** The answer a field posts: picked files stand in for the upload. */
    const valueOf = useCallback(
        (element: FieldElement): AnswerValue => {
            if (element.type === 'file' && (files[element.id]?.length ?? 0) > 0) return FILES_ATTACHED;
            return answers[element.id] ?? null;
        },
        [answers, files],
    );

    const visibility = useMemo(() => {
        const current: Answers = { ...answers };
        fields.forEach((element) => {
            current[element.id] = valueOf(element);
        });
        const resolved = resolveVisibility(schema, current);
        deferredIds.forEach((id) => {
            resolved[id] = false;
        });
        return resolved;
    }, [schema, answers, fields, valueOf, deferredIds]);

    const clearError = (id: string) =>
        setErrors((current) => {
            if (!current[id]) return current;
            const next = { ...current };
            delete next[id];
            return next;
        });

    const setAnswer = useCallback((id: string, value: AnswerValue) => {
        setAnswers((current) => ({ ...current, [id]: value }));
        clearError(id);
    }, []);

    const setFiles = useCallback((id: string, picked: File[]) => {
        setFileMap((current) => ({ ...current, [id]: picked }));
        clearError(id);
    }, []);

    /** Checks the visible fields; returns the id of the first problem, or null. */
    const validate = useCallback((): string | null => {
        const found: Record<string, string> = {};

        fields.forEach((element) => {
            if (visibility[element.id] === false) return;
            const value = valueOf(element);

            if (element.mandatory && isEmptyValue(value)) {
                found[element.id] = 'This field is required.';
                return;
            }

            if (isEmptyValue(value)) return;

            // An answer an edit leaves as it was saved passes, as on the server:
            // a date that was far enough ahead when picked must not block it.
            if (saved && JSON.stringify(value) === JSON.stringify(saved[element.id] ?? null)) return;

            const problem = answerProblem(element, value);
            if (problem) found[element.id] = problem;
        });

        setErrors(found);
        return Object.keys(found)[0] ?? null;
    }, [fields, visibility, valueOf, saved]);

    /** Every collected field, hidden ones posted empty (the submit / edit payload). */
    const entries = useCallback(
        (): FilledEntry[] =>
            fields.map((element) => {
                const hidden = visibility[element.id] === false;
                return {
                    id: element.id,
                    type: element.type,
                    label: element.label,
                    value: hidden ? null : valueOf(element),
                    hidden,
                };
            }),
        [fields, visibility, valueOf],
    );

    /** Picked attachments as files[el_id][], for a multipart post. */
    const attachments = useCallback(
        () =>
            Object.fromEntries(
                Object.entries(files).filter(([id, picked]) => picked.length > 0 && visibility[id] !== false),
            ),
        [files, visibility],
    );

    return { answers, files, errors, setErrors, visibility, setAnswer, setFiles, validate, entries, attachments };
}

export type FormFill = ReturnType<typeof useFormFill>;

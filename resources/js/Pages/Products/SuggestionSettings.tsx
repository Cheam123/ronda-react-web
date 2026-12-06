import { Link, useForm } from '@inertiajs/react';
import clsx from 'clsx';
import { useState, type FormEvent, type ReactNode } from 'react';
import PageHeader from '@/Components/surface/PageHeader';
import SurfacePage from '@/Components/surface/SurfacePage';
import { useUnsavedChanges } from '@/hooks/useUnsavedChanges';
import AppLayout from '@/Layouts/AppLayout';
import { errorMessage, postJson } from '@/lib/http';
import type { ApiEnvelope } from '@/types';
import type { ProductCheckResult, SuggestionSettings as Settings, SuggestionVersionSummary } from '@/types/catalogue';
import { CheckPanel, CheckTable } from './Suggestions';

interface SuggestionSettingsProps {
    settings: Settings;
    version: SuggestionVersionSummary;
    versions: SuggestionVersionSummary[];
    /** The newest offline check, of the settings in use. */
    check: ProductCheckResult | null;
    options: {
        groups: { value: string; label: string }[];
        parts: { value: string; label: string }[];
    };
}

/** What each group is, for its section. */
const GROUP_INTROS: Record<string, string> = {
    drink: 'Coffee, milk, syrups, tea and other drink ingredients.',
    food: 'Bakery ingredients, kitchen staples, frozen and protein.',
    consumable: 'Cups, lids, straws, boxes and other things the menu as a whole needs.',
};

function Section({ title, intro, children }: { title: string; intro: ReactNode; children: ReactNode }) {
    return (
        <div className="prod-form__section">
            <div className="prod-form__intro">
                <h2>{title}</h2>
                <p>{intro}</p>
            </div>
            <div className="prod-form__fields">{children}</div>
        </div>
    );
}

/**
 * Admin > Products > Suggestion settings: how much each part of a product's
 * fit weighs per product group, the lowest fit shown, how many show first,
 * and how long after a pitch an order counts. Every save is a new version
 * with a note saying why; try the draft against the offline check first.
 */
export default function SuggestionSettings({ settings, version, versions, check, options }: SuggestionSettingsProps) {
    const toText = (weights: Settings['weights']) =>
        Object.fromEntries(
            Object.entries(weights).map(([group, parts]) => [
                group,
                Object.fromEntries(Object.entries(parts).map(([part, value]) => [part, String(value)])),
            ]),
        );
    const { data, setData, post, processing, errors, isDirty, transform } = useForm({
        weights: toText(settings.weights) as Record<string, Record<string, string>>,
        min_score: String(Math.round(settings.min_score * 100)),
        limit: String(settings.limit),
        window_days: String(settings.window_days),
        note: '',
    });
    const [draft, setDraft] = useState<ProductCheckResult | null>(null);
    const [trying, setTrying] = useState(false);
    const [tryError, setTryError] = useState<string | null>(null);
    const fieldErrors = errors as Record<string, string | undefined>;

    useUnsavedChanges(isDirty, 'the suggestion settings');

    const body = () => ({
        weights: data.weights,
        min_score: Number(data.min_score) / 100,
        limit: Number(data.limit),
        window_days: Number(data.window_days),
    });

    const setWeight = (group: string, part: string, value: string) =>
        setData('weights', { ...data.weights, [group]: { ...data.weights[group], [part]: value } });

    const tryDraft = async () => {
        setTrying(true);
        setTryError(null);
        try {
            const response = await postJson<
                ApiEnvelope<{ draft: ProductCheckResult; current: ProductCheckResult | null }>
            >(route('product.suggestions.preview'), body());
            setDraft(response.data?.draft ?? null);
        } catch (caught) {
            setTryError(errorMessage(caught, 'The settings could not be tried. Check the numbers and try again.'));
        } finally {
            setTrying(false);
        }
    };

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        // Sent as numbers: the lowest fit as a share, the rest as typed.
        transform((current) => ({ ...current, ...body() }));
        post(route('product.suggestions.save'), { preserveScroll: true });
    };

    return (
        <AppLayout title="Suggestion settings">
            <SurfacePage>
                <PageHeader
                    crumbs={[
                        { label: 'Home', href: '/index' },
                        { label: 'Admin' },
                        { label: 'Products', href: route('product.index') },
                        { label: 'Suggestion performance', href: route('product.suggestions') },
                        { label: 'Settings' },
                    ]}
                    title="Suggestion settings"
                    lede={`What a product's fit is made of. Version ${version.number} is in use since ${version.date_label}. Saving makes a new version; the old ones stay, so you can compare what reps and outlets did with each.`}
                />

                <div className="rd-grid">
                    <form className="rd-panel rd-panel--flush rd-span-8 prod-form" onSubmit={submit} noValidate>
                        {options.groups.map((group) => {
                            const weights = data.weights[group.value] ?? {};
                            const total = Object.values(weights).reduce((sum, value) => sum + (Number(value) || 0), 0);

                            return (
                                <Section
                                    key={group.value}
                                    title={group.label}
                                    intro={
                                        <>
                                            {GROUP_INTROS[group.value]} Each part counts by its share of the weights a
                                            product has known parts for. A part that isn&apos;t known is left out.
                                        </>
                                    }
                                >
                                    <div className="sugg-weights">
                                        {options.parts.map((part) => {
                                            const id = `w-${group.value}-${part.value}`;
                                            const error = fieldErrors[`weights.${group.value}.${part.value}`];
                                            const value = Number(weights[part.value]) || 0;

                                            return (
                                                <div key={part.value} className="rd-field">
                                                    <label className="rd-field__label" htmlFor={id}>
                                                        {part.label}
                                                    </label>
                                                    <input
                                                        id={id}
                                                        type="number"
                                                        min={0}
                                                        max={100}
                                                        step="any"
                                                        className={clsx('rd-input', error && 'is-invalid')}
                                                        value={weights[part.value] ?? ''}
                                                        onChange={(event) =>
                                                            setWeight(group.value, part.value, event.target.value)
                                                        }
                                                    />
                                                    {error ? (
                                                        <span className="rd-field__error">{error}</span>
                                                    ) : (
                                                        <span className="rd-field__hint">
                                                            {total > 0
                                                                ? `${Math.round((value / total) * 100)}% of the fit`
                                                                : '—'}
                                                        </span>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                </Section>
                            );
                        })}

                        <Section
                            title="What reps see"
                            intro="How good a fit must be to show, and how many show before “Show more”."
                        >
                            <div className="sugg-weights">
                                <NumberField
                                    id="min_score"
                                    label="Lowest fit shown"
                                    hint="Out of 100."
                                    value={data.min_score}
                                    error={fieldErrors.min_score}
                                    min={0}
                                    max={100}
                                    onChange={(value) => setData('min_score', value)}
                                />
                                <NumberField
                                    id="limit"
                                    label="Shown first"
                                    hint="The rest wait under Show more."
                                    value={data.limit}
                                    error={fieldErrors.limit}
                                    min={1}
                                    max={10}
                                    onChange={(value) => setData('limit', value)}
                                />
                                <NumberField
                                    id="window_days"
                                    label="Days an order counts"
                                    hint="An order this long after a pitch counts as bought because of it."
                                    value={data.window_days}
                                    error={fieldErrors.window_days}
                                    min={7}
                                    max={90}
                                    onChange={(value) => setData('window_days', value)}
                                />
                            </div>
                        </Section>

                        <Section title="Why" intro="Required. The next person reads this when they compare versions.">
                            <div className="rd-field">
                                <label className="rd-field__label" htmlFor="note">
                                    What changed, and why
                                </label>
                                <textarea
                                    id="note"
                                    className={clsx('rd-input', fieldErrors.note && 'is-invalid')}
                                    rows={3}
                                    maxLength={500}
                                    placeholder="Price counts more for consumables: most turn-downs said too expensive."
                                    value={data.note}
                                    onChange={(event) => setData('note', event.target.value)}
                                />
                                {fieldErrors.note && <span className="rd-field__error">{fieldErrors.note}</span>}
                            </div>
                        </Section>

                        <div className="prod-form__foot">
                            <Link href={route('product.suggestions')} className="rd-btn rd-btn--quiet rd-btn--lg">
                                Cancel
                            </Link>
                            <span className="flex-grow-1" />
                            <button
                                type="button"
                                className="rd-btn rd-btn--lg"
                                disabled={trying || processing}
                                onClick={tryDraft}
                            >
                                {trying ? 'Trying…' : 'Try these settings'}
                            </button>
                            <button type="submit" className="rd-btn rd-btn--primary rd-btn--lg" disabled={processing}>
                                {processing && <span className="spinner-border spinner-border-sm" aria-hidden="true" />}
                                Save as version {versions.length + 1}
                            </button>
                        </div>
                    </form>

                    <aside className="rd-span-4 d-flex flex-column gap-4">
                        {tryError && (
                            <p className="rd-status rd-status--critical" role="alert">
                                {tryError}
                            </p>
                        )}
                        {draft && (
                            <section className="rd-panel" aria-labelledby="draft-title">
                                <div>
                                    <h2 id="draft-title" className="rd-panel__title">
                                        These settings
                                    </h2>
                                    <p className="rd-panel__sub">
                                        The offline check with the draft, against the settings in use
                                        (&ldquo;now&rdquo;). Not saved.
                                    </p>
                                </div>
                                <CheckTable check={draft} against={check} />
                            </section>
                        )}
                        <CheckPanel check={check} title="Settings in use" />

                        <section className="rd-panel" aria-labelledby="history-title">
                            <h2 id="history-title" className="rd-panel__title">
                                Versions
                            </h2>
                            <ol className="sugg-history" reversed>
                                {versions.map((item) => (
                                    <li key={item.id}>
                                        <span className="sugg-history__head">
                                            Version {item.number}
                                            {item.current && <span className="rd-chip ms-2">In use</span>}
                                        </span>
                                        <span className="sugg-history__note">{item.note}</span>
                                        <span className="rd-muted sugg-table__note">
                                            {item.date_label}
                                            {item.by ? ` by ${item.by}` : ''}
                                        </span>
                                    </li>
                                ))}
                            </ol>
                        </section>
                    </aside>
                </div>
            </SurfacePage>
        </AppLayout>
    );
}

function NumberField({
    id,
    label,
    hint,
    value,
    error,
    min,
    max,
    onChange,
}: {
    id: string;
    label: string;
    hint: string;
    value: string;
    error: string | undefined;
    min: number;
    max: number;
    onChange: (value: string) => void;
}) {
    return (
        <div className="rd-field">
            <label className="rd-field__label" htmlFor={id}>
                {label}
            </label>
            <input
                id={id}
                type="number"
                min={min}
                max={max}
                className={clsx('rd-input', error && 'is-invalid')}
                value={value}
                onChange={(event) => onChange(event.target.value)}
            />
            {error ? <span className="rd-field__error">{error}</span> : <span className="rd-field__hint">{hint}</span>}
        </div>
    );
}

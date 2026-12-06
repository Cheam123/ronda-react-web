import { Link } from '@inertiajs/react';
import clsx from 'clsx';
import { useState } from 'react';
import { formatMoney, listWords, pluralize, quantityWithUnit } from '@/lib/format';
import { errorMessage, postJson } from '@/lib/http';
import type { ApiEnvelope } from '@/types';
import type { FeedbackStatus, ProductSuggestion, ProductSuggestionList, SuggestionAnswers } from '@/types/leads';
import { AnswerNote, NotInterestedReasons, OutcomeButtons } from './SuggestionOutcome';

/** Reasons shown on a card before "more reasons"; the strongest come first. */
const REASONS_SHOWN = 3;

interface Answer {
    status: FeedbackStatus | 'cleared';
    reason?: string | null;
    note?: string | null;
}

/**
 * An outlet's product suggestions: the catalogue products that fit it best,
 * each with why, how they could use it and what the rep did with it. Worked
 * out by rules from the outlet's menu, profile, needs, orders and the places
 * around it. Nothing here is decided by AI.
 */
export default function ProductSuggestionsPanel({
    list,
    leadId,
    canOrder,
    currency,
}: {
    list: ProductSuggestionList;
    leadId: number;
    canOrder: boolean;
    currency: string;
}) {
    const [answers, setAnswers] = useState<SuggestionAnswers>(list.answers);
    const [saving, setSaving] = useState<number | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [showMore, setShowMore] = useState(false);

    const answer = async (productId: number, next: Answer) => {
        setSaving(productId);
        setError(null);
        try {
            const response = await postJson<ApiEnvelope<SuggestionAnswers>>(
                route('lead.recommendations.feedback', leadId),
                { product_id: productId, ...next },
            );
            if (response.data) setAnswers(response.data);
        } catch (caught) {
            setError(errorMessage(caught, 'Your answer could not be saved. Please try again.'));
        } finally {
            setSaving(null);
        }
    };

    const card = (item: ProductSuggestion) => (
        <SuggestionCard
            key={item.product_id}
            item={item}
            leadId={leadId}
            canOrder={canOrder}
            currency={currency}
            statuses={list.statuses}
            reasons={list.reasons}
            status={answers.product_feedback[item.product_id] ?? null}
            reason={answers.product_reasons[item.product_id] ?? null}
            note={answers.product_notes[item.product_id] ?? null}
            busy={saving === item.product_id}
            onAnswer={(next) => answer(item.product_id, next)}
        />
    );

    return (
        <section aria-labelledby="suggestions-title">
            <h3 id="suggestions-title" className="menu-tab__title">
                Product suggestions <span className="rd-muted">{list.suggestions.length}</span>
            </h3>
            {list.based_on.length > 0 && (
                <p className="lead-activity__note">
                    Based on {listWords(list.based_on)}. Worked out by Ronda&apos;s rules, not by AI.
                </p>
            )}
            {list.missing.length > 0 && (
                <ul className="suggestion-missing" aria-label="What would make the suggestions closer">
                    {list.missing.map((text) => (
                        <li key={text}>
                            <i className="mdi mdi-information-outline" aria-hidden="true" />
                            {text}
                        </li>
                    ))}
                </ul>
            )}
            {error && (
                <p className="rd-status rd-status--critical" role="alert">
                    {error}
                </p>
            )}
            {list.suggestions.length === 0 ? (
                <p className="lead-activity__note">
                    {list.based_on.length === 0
                        ? 'Too little is known about this outlet for product suggestions yet. Fill in its type and what it needs, or add its menu.'
                        : 'No product suggestions right now. Nothing in the catalogue fits this outlet well enough, or it already buys or turned down the ones that would.'}
                </p>
            ) : (
                <div className="menu-ideas">{list.suggestions.map(card)}</div>
            )}
            {list.more.length > 0 && (
                <>
                    <button
                        type="button"
                        className="rd-btn rd-btn--sm align-self-start"
                        aria-expanded={showMore}
                        aria-controls="suggestions-more"
                        onClick={() => setShowMore(!showMore)}
                    >
                        <i className={`mdi ${showMore ? 'mdi-chevron-up' : 'mdi-chevron-down'}`} aria-hidden="true" />
                        {showMore ? 'Show fewer' : `Show ${pluralize(list.more.length, 'more product')}`}
                    </button>
                    {showMore && (
                        <div className="menu-ideas" id="suggestions-more">
                            {list.more.map(card)}
                        </div>
                    )}
                </>
            )}
        </section>
    );
}

/** One product: how well it fits and why, how they could use it, and what the rep did with it. */
function SuggestionCard({
    item,
    leadId,
    canOrder,
    currency,
    statuses,
    reasons,
    status,
    reason,
    note,
    busy,
    onAnswer,
}: {
    item: ProductSuggestion;
    leadId: number;
    canOrder: boolean;
    currency: string;
    statuses: Record<FeedbackStatus, string>;
    reasons: Record<string, string>;
    status: FeedbackStatus | null;
    reason: string | null;
    note: string | null;
    busy: boolean;
    onAnswer: (answer: Answer) => void;
}) {
    const [allReasons, setAllReasons] = useState(false);
    const titleId = `suggestion-${item.product_id}`;
    const turnedDown = status === 'not_interested' || status === 'already_using';
    const orderHref = route('lead.orders.create', {
        id: leadId,
        suggested: [item.product_id, item.quantity ?? 0, item.suggestion_id].filter((part) => part !== null).join(':'),
    });
    const quantity = item.quantity === null ? null : quantityWithUnit(item.quantity, item.unit);

    return (
        <article className={clsx('drink-card', turnedDown && 'drink-card--declined')} aria-labelledby={titleId}>
            <div className="drink-card__head">
                <div className="d-flex flex-column gap-1" style={{ minWidth: 0 }}>
                    <h4 id={titleId} className="drink-card__name m-0">
                        {item.name}
                    </h4>
                    <span className="drink-card__meta">
                        {item.category ?? item.group_label} &middot; {currency} {formatMoney(item.unit_price)} per{' '}
                        {item.unit ?? 'unit'}
                    </span>
                </div>
                <span
                    className={clsx('fit-badge', `fit-badge--${item.level}`)}
                    title={`Fit ${Math.round(item.score * 100)} out of 100`}
                >
                    {item.level_label}
                    <span className="fit-badge__score">{Math.round(item.score * 100)}</span>
                </span>
            </div>

            {item.reasons.length > 0 && (
                <ul className="menu-reasons" id={`${titleId}-reasons`}>
                    {(allReasons ? item.reasons : item.reasons.slice(0, REASONS_SHOWN)).map((text) => (
                        <li key={text}>
                            <i className="mdi mdi-check" aria-hidden="true" />
                            {text}
                        </li>
                    ))}
                </ul>
            )}
            {item.reasons.length > REASONS_SHOWN && (
                <button
                    type="button"
                    className="menu-reasons__more"
                    aria-expanded={allReasons}
                    aria-controls={`${titleId}-reasons`}
                    onClick={() => setAllReasons(!allReasons)}
                >
                    {allReasons ? 'Fewer reasons' : pluralize(item.reasons.length - REASONS_SHOWN, 'more reason')}
                </button>
            )}

            <Uses item={item} />

            {item.goes_with.length > 0 && (
                <p className="drink-card__has">
                    <span>Goes with</span> {item.goes_with.join(', ')}
                </p>
            )}

            <p className="suggestion-pitch">
                <span>You could say</span> &ldquo;{item.talking_point}&rdquo;
            </p>

            <div className="drink-card__foot">
                {canOrder && (
                    <Link href={orderHref} className="rd-btn rd-btn--sm">
                        <i className="mdi mdi-cart-plus" aria-hidden="true" />
                        {quantity ? `Order ${quantity}` : 'Order this product'}
                    </Link>
                )}
                {quantity && item.monthly_value !== null && (
                    <span className="drink-card__meta">
                        A starting month: {quantity}, about {currency} {formatMoney(item.monthly_value)}
                    </span>
                )}
            </div>

            <OutcomeButtons
                name={item.name}
                statuses={statuses}
                status={status}
                busy={busy}
                onPick={(next) => onAnswer({ status: next, note })}
            />
            {status === 'not_interested' && (
                <NotInterestedReasons
                    name={item.name}
                    reasons={reasons}
                    value={reason}
                    busy={busy}
                    onPick={(picked) => onAnswer({ status: 'not_interested', reason: picked, note })}
                />
            )}
            {status && (
                <AnswerNote
                    name={item.name}
                    note={note}
                    busy={busy}
                    onSave={(text) => onAnswer({ status, reason, note: text })}
                />
            )}
        </article>
    );
}

/** How the outlet could use the product: what on their menu it goes into, new drinks, other uses. */
function Uses({ item }: { item: ProductSuggestion }) {
    const { on_menu: onMenu, new_drinks: newDrinks, other } = item.uses;
    if (onMenu.length === 0 && newDrinks.length === 0 && other.length === 0) {
        return null;
    }

    return (
        <div className="suggestion-uses">
            <span className="suggestion-uses__label">How they can use it</span>
            {onMenu.length > 0 && (
                <p className="drink-card__needs">
                    <span>On their menu</span> {onMenu.join(', ')}
                </p>
            )}
            {newDrinks.length > 0 && (
                <p className="drink-card__needs">
                    <span>Drinks it makes</span> {newDrinks.join(', ')}
                </p>
            )}
            {other.length > 0 && (
                <p className="drink-card__needs">
                    <span>Also used for</span> {other.join(', ')}
                </p>
            )}
        </div>
    );
}

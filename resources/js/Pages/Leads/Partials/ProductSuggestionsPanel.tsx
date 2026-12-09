import { Link } from '@inertiajs/react';
import clsx from 'clsx';
import { useState } from 'react';
import { formatMoney, listWords, pluralize } from '@/lib/format';
import { errorMessage, postJson } from '@/lib/http';
import type { ApiEnvelope } from '@/types';
import type {
    FeedbackStatus,
    OutletOpportunity,
    ProductSuggestion,
    ProductSuggestionList,
    SuggestionAnswers,
} from '@/types/leads';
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
 * each with why, how they could use it and what the rep did with it. Ronda
 * ranks them from the outlet's type, main customers, the places around it,
 * its orders and how close each product is to Claude's reading of the outlet.
 * Claude describes the outlet and the products beforehand; it never picks or
 * orders them.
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
            <h3 id="suggestions-title" className="suggestions-tab__title">
                Product suggestions <span className="rd-muted">{list.suggestions.length}</span>
            </h3>
            {list.opportunity && <OpportunityNote opportunity={list.opportunity} />}
            {list.based_on.length > 0 && (
                <p className="lead-activity__note">
                    Based on {listWords(list.based_on)}. Ronda ranks the products; Claude never picks them.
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
                        ? 'Too little is known about this outlet for product suggestions yet. Fill in its type and main customers, and put it on the map.'
                        : 'No product suggestions right now. Nothing in the catalogue fits this outlet well enough, or it already buys or turned down the ones that would.'}
                </p>
            ) : (
                <div className="suggestion-cards">{list.suggestions.map(card)}</div>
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
                        <div className="suggestion-cards" id="suggestions-more">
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
    const turnedDown = status === 'not_interested' || status === 'not_applicable' || status === 'already_using';
    // Quantity 0: the rep fills in the amount on the order.
    const orderHref = route('lead.orders.create', {
        id: leadId,
        suggested: [item.product_id, 0, item.suggestion_id].filter((part) => part !== null).join(':'),
    });

    return (
        <article className={clsx('drink-card', turnedDown && 'drink-card--declined')} aria-labelledby={titleId}>
            <div className="drink-card__head">
                <div className="d-flex flex-column gap-1" style={{ minWidth: 0 }}>
                    <h4 id={titleId} className="drink-card__name m-0">
                        {item.name}
                    </h4>
                    <span className="drink-card__meta">
                        {item.category ?? 'Product'} &middot; {currency} {formatMoney(item.unit_price)} per{' '}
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
                <ul className="suggestion-reasons" id={`${titleId}-reasons`}>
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
                    className="suggestion-reasons__more"
                    aria-expanded={allReasons}
                    aria-controls={`${titleId}-reasons`}
                    onClick={() => setAllReasons(!allReasons)}
                >
                    {allReasons ? 'Fewer reasons' : pluralize(item.reasons.length - REASONS_SHOWN, 'more reason')}
                </button>
            )}

            <Uses item={item} />

            <p className="suggestion-pitch">
                <span>You could say</span> &ldquo;{item.talking_point}&rdquo;
            </p>

            <div className="drink-card__foot">
                {canOrder && (
                    <Link href={orderHref} className="rd-btn rd-btn--sm">
                        <i className="mdi mdi-cart-plus" aria-hidden="true" />
                        Order this product
                    </Link>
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

/**
 * Claude's reading of the outlet, written in the background from its type,
 * customers, goals and area: possibilities a rep can check on the visit.
 */
function OpportunityNote({ opportunity }: { opportunity: OutletOpportunity }) {
    const lines = [...opportunity.opportunities, ...opportunity.needs];

    return (
        <section className="suggestion-opportunity" aria-labelledby="opportunity-title">
            <h4 id="opportunity-title" className="suggestion-opportunity__title">
                What Ronda sees in this outlet
            </h4>
            {opportunity.summary && <p className="suggestion-opportunity__summary">{opportunity.summary}</p>}
            {lines.length > 0 && (
                <ul className="suggestion-opportunity__lines">
                    {lines.map((line) => (
                        <li key={line}>{line}</li>
                    ))}
                </ul>
            )}
            <p className="suggestion-opportunity__meta">
                Possibilities, not facts. Written by Claude
                {opportunity.date_label ? ` on ${opportunity.date_label}` : ''} from the outlet&apos;s details and area.
            </p>
        </section>
    );
}

/** How the outlet could use the product: drinks it makes, and other uses. */
function Uses({ item }: { item: ProductSuggestion }) {
    const { drinks, other } = item.uses;
    if (drinks.length === 0 && other.length === 0) {
        return null;
    }

    return (
        <div className="suggestion-uses">
            <span className="suggestion-uses__label">How they can use it</span>
            {drinks.length > 0 && (
                <p className="drink-card__needs">
                    <span>Drinks it makes</span> {drinks.join(', ')}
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

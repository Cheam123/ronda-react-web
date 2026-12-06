import { Link, router } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import SearchSelect from '@/Components/form/SearchSelect';
import PageHeader from '@/Components/surface/PageHeader';
import SurfacePage from '@/Components/surface/SurfacePage';
import { useFilters } from '@/hooks/useFilters';
import AppLayout from '@/Layouts/AppLayout';
import { formatNumber, pluralize } from '@/lib/format';
import type {
    ProductCheckResult,
    SuggestionReport,
    SuggestionTotals,
    SuggestionVersionSummary,
} from '@/types/catalogue';

interface SuggestionsProps {
    report: SuggestionReport;
    /** The newest offline check; null before the first one. */
    check: ProductCheckResult | null;
    version: SuggestionVersionSummary;
    filters: { version: string; category: string; type: string };
    options: {
        versions: { value: number; label: string }[];
        categories: { value: string; label: string }[];
        types: { value: number; label: string }[];
    };
}

/** "42%", or a dash when there is nothing to divide by yet. */
const pct = (value: number | null | undefined) =>
    value === null || value === undefined ? '—' : `${Math.round(value * 100)}%`;

function Panel({ id, title, sub, children }: { id: string; title: string; sub?: ReactNode; children: ReactNode }) {
    return (
        <section className="rd-panel" aria-labelledby={id}>
            <div>
                <h2 id={id} className="rd-panel__title">
                    {title}
                </h2>
                {sub && <p className="rd-panel__sub">{sub}</p>}
            </div>
            {children}
        </section>
    );
}

/** The funnel and rates as table cells, for the breakdown tables. */
function TotalsCells({ totals }: { totals: SuggestionTotals }) {
    return (
        <>
            <td className="text-end">{formatNumber(totals.suggested)}</td>
            <td className="text-end">{formatNumber(totals.pitched)}</td>
            <td className="text-end">{formatNumber(totals.interested)}</td>
            <td className="text-end">{formatNumber(totals.purchased)}</td>
            <td className="text-end">{pct(totals.pitch_rate)}</td>
            <td className="text-end">{pct(totals.interest_rate)}</td>
            <td className="text-end">{pct(totals.conversion)}</td>
        </>
    );
}

const TOTALS_HEAD = ['Suggested', 'Pitched', 'Interested', 'Bought', 'Pitch rate', 'Interest', 'Conversion'];

/**
 * Admin > Products > Suggestion performance: how product suggestions are
 * doing with reps and outlets, why products are turned down, what needs an
 * admin's attention, and the offline check against simple picks.
 */
export default function Suggestions({ report, check, version, filters, options }: SuggestionsProps) {
    const { values, choose } = useFilters(route('product.suggestions'), filters);
    const [checking, setChecking] = useState(false);
    const totals = report.totals;
    const filtered = Boolean(filters.version || filters.category || filters.type);

    const runCheck = () =>
        router.post(
            route('product.suggestions.check'),
            {},
            {
                preserveScroll: true,
                onStart: () => setChecking(true),
                onFinish: () => setChecking(false),
            },
        );

    return (
        <AppLayout title="Suggestion performance">
            <SurfacePage>
                <PageHeader
                    crumbs={[
                        { label: 'Home', href: '/index' },
                        { label: 'Admin' },
                        { label: 'Products', href: route('product.index') },
                        { label: 'Suggestion performance' },
                    ]}
                    title="Suggestion performance"
                    lede="How product suggestions are doing with reps and outlets. Ronda never changes its own settings: when something here needs fixing, change the product's tags or the suggestion settings, then compare the versions."
                    actions={
                        <Link href={route('product.suggestions.settings')} className="rd-btn rd-btn--lg">
                            <i className="mdi mdi-tune-variant" aria-hidden="true" />
                            Suggestion settings
                        </Link>
                    }
                />

                <div className="sugg-filters">
                    <SearchSelect
                        compact
                        ariaLabel="Settings version"
                        clearable={false}
                        menuMinWidth={320}
                        options={[{ value: '', label: 'Every version' }, ...options.versions]}
                        value={values.version}
                        onChange={(value) => choose({ version: value })}
                    />
                    <SearchSelect
                        compact
                        ariaLabel="Product category"
                        clearable={false}
                        options={[{ value: '', label: 'Every category' }, ...options.categories]}
                        value={values.category}
                        onChange={(value) => choose({ category: value })}
                    />
                    <SearchSelect
                        compact
                        ariaLabel="Outlet type"
                        clearable={false}
                        options={[{ value: '', label: 'Every outlet type' }, ...options.types]}
                        value={values.type}
                        onChange={(value) => choose({ type: value })}
                    />
                    <span className="rd-muted sugg-filters__version">
                        In use: version {version.number}, {version.date_label}
                    </span>
                </div>

                <section className="rd-panel rd-panel--flush prod-summary sugg-summary" aria-label="Suggestion funnel">
                    <div className="prod-summary__cell">
                        <span className="prod-summary__label">Suggested</span>
                        <span className="prod-summary__value">{formatNumber(totals.suggested)}</span>
                        <span className="sugg-summary__note">Products shown at an outlet</span>
                    </div>
                    <div className="prod-summary__cell">
                        <span className="prod-summary__label">Pitched</span>
                        <span className="prod-summary__value">
                            {formatNumber(totals.pitched)} <span className="rd-kpi__of">{pct(totals.pitch_rate)}</span>
                        </span>
                        <span className="sugg-summary__note">
                            Reps agreed with {pct(totals.acceptance)} of the ones they answered
                        </span>
                    </div>
                    <div className="prod-summary__cell">
                        <span className="prod-summary__label">Interested</span>
                        <span className="prod-summary__value">
                            {formatNumber(totals.interested)}{' '}
                            <span className="rd-kpi__of">{pct(totals.interest_rate)}</span>
                        </span>
                        <span className="sugg-summary__note">Of the products pitched</span>
                    </div>
                    <div className="prod-summary__cell">
                        <span className="prod-summary__label">Bought</span>
                        <span className="prod-summary__value">
                            {formatNumber(totals.purchased)}{' '}
                            <span className="rd-kpi__of">{pct(totals.conversion)}</span>
                        </span>
                        <span className="sugg-summary__note">
                            {totals.direct} from the order button.{' '}
                            {totals.waiting > 0
                                ? `${pluralize(totals.waiting, 'pitch', 'pitches')} still inside the ${report.window_days} days.`
                                : `Counted ${report.window_days} days after the pitch.`}
                        </span>
                    </div>
                </section>

                {totals.suggested === 0 && (
                    <p className="rd-status" role="status">
                        {filtered
                            ? 'No suggestions match these filters.'
                            : 'No suggestions have been shown yet. They are saved when a rep opens an outlet’s Product suggestions, on the web or in the app.'}
                    </p>
                )}

                <div className="rd-grid">
                    <div className="rd-span-8 d-flex flex-column gap-4">
                        <Panel
                            id="improve-title"
                            title="What needs improvement"
                            sub={`Patterns in what reps and outlets said, once a product has been pitched often enough to tell. Nothing here changes a score.`}
                        >
                            {report.improve.length === 0 ? (
                                <p className="lead-activity__note mb-0">
                                    Nothing to look at yet. A product needs a few pitches before Ronda can see a
                                    pattern.
                                </p>
                            ) : (
                                <ul className="sugg-flags">
                                    {report.improve.map((flag) => (
                                        <li
                                            key={`${flag.product_id}-${flag.kind}`}
                                            className={`sugg-flags__item is-${flag.kind}`}
                                        >
                                            <span className="sugg-flags__title">
                                                <Link href={route('product.edit', flag.product_id)}>{flag.name}</Link>:{' '}
                                                {flag.title}
                                            </span>
                                            <span className="sugg-flags__detail">{flag.detail}</span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Panel>

                        <Panel
                            id="products-title"
                            title="By product"
                            sub="Every product that has been suggested, most suggested first."
                        >
                            {report.by_product.length === 0 ? (
                                <p className="lead-activity__note mb-0">No products suggested yet.</p>
                            ) : (
                                <div className="table-responsive">
                                    <table className="rd-table sugg-table">
                                        <thead>
                                            <tr>
                                                <th scope="col">Product</th>
                                                {TOTALS_HEAD.map((label) => (
                                                    <th key={label} scope="col" className="text-end">
                                                        {label}
                                                    </th>
                                                ))}
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {report.by_product.map((row) => (
                                                <tr key={row.product_id}>
                                                    <th scope="row">
                                                        <Link href={route('product.view', row.product_id)}>
                                                            {row.name}
                                                        </Link>
                                                    </th>
                                                    <TotalsCells totals={row} />
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </Panel>

                        <Panel
                            id="versions-title"
                            title="Settings versions"
                            sub="Each save of the suggestion settings is a version. Keep a new one only if it does better than the one before."
                        >
                            <div className="table-responsive">
                                <table className="rd-table sugg-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Version</th>
                                            {TOTALS_HEAD.map((label) => (
                                                <th key={label} scope="col" className="text-end">
                                                    {label}
                                                </th>
                                            ))}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {report.by_version.map((row) => (
                                            <tr key={row.id}>
                                                <th scope="row">
                                                    <span className="d-block">
                                                        Version {row.number}
                                                        {row.current && <span className="rd-chip ms-2">In use</span>}
                                                    </span>
                                                    <span className="rd-muted sugg-table__note">
                                                        {row.note} &middot; {row.date_label}
                                                        {row.by ? ` by ${row.by}` : ''}
                                                    </span>
                                                </th>
                                                <TotalsCells totals={row} />
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </Panel>
                    </div>

                    <aside className="rd-span-4 d-flex flex-column gap-4">
                        <Panel
                            id="reasons-title"
                            title="Why products are turned down"
                            sub="The newest answer at each outlet."
                        >
                            {report.reasons.length === 0 ? (
                                <p className="lead-activity__note mb-0">No turn-downs yet.</p>
                            ) : (
                                <table className="rd-table sugg-table">
                                    <tbody>
                                        {report.reasons.map((row) => (
                                            <tr key={row.label}>
                                                <th scope="row">{row.label}</th>
                                                <td className="text-end">{row.count}</td>
                                                <td className="text-end rd-muted">{pct(row.share)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            )}
                        </Panel>

                        <CheckPanel check={check} checking={checking} onCheck={runCheck} />

                        <Panel id="categories-title" title="By product category">
                            <SmallBreakdown
                                rows={report.by_category.map((row) => ({
                                    key: row.category,
                                    label: row.label,
                                    totals: row,
                                }))}
                            />
                        </Panel>

                        <Panel id="types-title" title="By outlet type">
                            <SmallBreakdown
                                rows={report.by_type.map((row) => ({
                                    key: String(row.type),
                                    label: row.label,
                                    totals: row,
                                }))}
                            />
                        </Panel>

                        {report.untagged.length > 0 && (
                            <Panel
                                id="untagged-title"
                                title="Products Ronda can't suggest"
                                sub="Nothing says who or what they are for: no outlet types, uses or menus, and no drink uses them."
                            >
                                <ul className="sugg-untagged">
                                    {report.untagged.map((product) => (
                                        <li key={product.id}>
                                            <Link href={route('product.edit', product.id)}>{product.name}</Link>
                                        </li>
                                    ))}
                                </ul>
                            </Panel>
                        )}
                    </aside>
                </div>
            </SurfacePage>
        </AppLayout>
    );
}

/** Suggested, pitched and conversion per product category or outlet type. */
function SmallBreakdown({ rows }: { rows: { key: string; label: string; totals: SuggestionTotals }[] }) {
    if (rows.length === 0) {
        return <p className="lead-activity__note mb-0">Nothing yet.</p>;
    }

    return (
        <table className="rd-table sugg-table">
            <thead>
                <tr>
                    <th scope="col">
                        <span className="visually-hidden">Name</span>
                    </th>
                    <th scope="col" className="text-end">
                        Suggested
                    </th>
                    <th scope="col" className="text-end">
                        Pitched
                    </th>
                    <th scope="col" className="text-end">
                        Conversion
                    </th>
                </tr>
            </thead>
            <tbody>
                {rows.map((row) => (
                    <tr key={row.key}>
                        <th scope="row">{row.label}</th>
                        <td className="text-end">{formatNumber(row.totals.suggested)}</td>
                        <td className="text-end">{pct(row.totals.pitch_rate)}</td>
                        <td className="text-end">{pct(row.totals.conversion)}</td>
                    </tr>
                ))}
            </tbody>
        </table>
    );
}

/** The offline check: precision and recall against the most popular products and random picks. */
export function CheckPanel({
    check,
    checking,
    onCheck,
    title = 'Offline check',
}: {
    check: ProductCheckResult | null;
    checking?: boolean;
    onCheck?: () => void;
    title?: string;
}) {
    return (
        <Panel
            id="check-title"
            title={title}
            sub="A quarter of each outlet's ordered products are hidden; how many does the top 5 find? Against the most popular products and random picks."
        >
            {check === null ? (
                <p className="lead-activity__note mb-0">Not run yet.</p>
            ) : (
                <>
                    <CheckTable check={check} />
                    <p className="lead-activity__note mb-0">
                        {check.outlets} outlets, settings version {check.version}. The area around an outlet changes the
                        top {check.k} at {pct(check.area.changed)} of the {check.area.outlets} with an area profile.{' '}
                        {check.variety.products} of {check.variety.active} active products make a top list.
                    </p>
                    <p className="sugg-caveat">
                        The demo orders were made by a generator, so this shows how closely the rules agree with it, not
                        how well they sell. Real orders are the real test.
                    </p>
                </>
            )}
            {onCheck && (
                <button
                    type="button"
                    className="rd-btn rd-btn--sm align-self-start"
                    disabled={checking}
                    onClick={onCheck}
                >
                    <i className="mdi mdi-refresh" aria-hidden="true" />
                    {checking ? 'Checking…' : check ? 'Check again' : 'Run the check'}
                </button>
            )}
        </Panel>
    );
}

export function CheckTable({ check, against }: { check: ProductCheckResult; against?: ProductCheckResult | null }) {
    const rows: { label: string; key: 'engine' | 'popularity' | 'random' }[] = [
        { label: 'Product suggestions', key: 'engine' },
        { label: 'Most popular', key: 'popularity' },
        { label: 'Random', key: 'random' },
    ];

    return (
        <table className="rd-table sugg-table">
            <thead>
                <tr>
                    <th scope="col">
                        <span className="visually-hidden">Picks</span>
                    </th>
                    <th scope="col" className="text-end">
                        Precision@{check.k}
                    </th>
                    <th scope="col" className="text-end">
                        Recall@{check.k}
                    </th>
                </tr>
            </thead>
            <tbody>
                {rows.map((row) => (
                    <tr key={row.key}>
                        <th scope="row">{row.label}</th>
                        <td className="text-end">
                            {pct(check[row.key].precision)}
                            {against && row.key === 'engine' && (
                                <span className="rd-muted d-block sugg-table__note">
                                    now {pct(against.engine.precision)}
                                </span>
                            )}
                        </td>
                        <td className="text-end">
                            {pct(check[row.key].recall)}
                            {against && row.key === 'engine' && (
                                <span className="rd-muted d-block sugg-table__note">
                                    now {pct(against.engine.recall)}
                                </span>
                            )}
                        </td>
                    </tr>
                ))}
            </tbody>
        </table>
    );
}

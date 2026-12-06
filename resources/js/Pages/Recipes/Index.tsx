import { Link, router, usePage } from '@inertiajs/react';
import clsx from 'clsx';
import { useState, type FormEvent } from 'react';
import SearchSelect from '@/Components/form/SearchSelect';
import Dialog from '@/Components/surface/Dialog';
import PageHeader from '@/Components/surface/PageHeader';
import Segmented from '@/Components/surface/Segmented';
import SurfacePage from '@/Components/surface/SurfacePage';
import { useFilters } from '@/hooks/useFilters';
import AppLayout from '@/Layouts/AppLayout';
import { formatMoney, pluralize } from '@/lib/format';
import type { PageProps, QueryParams } from '@/types';
import type { RecipeOptions, RecipeRow } from '@/types/catalogue';

/** "blocked": active drinks product suggestions can't show as a use. */
type Status = '1' | '0' | 'all' | 'blocked';

interface RecipesIndexProps {
    recipes: RecipeRow[];
    /** blocked: active drinks product suggestions can't show as a use (an inactive product). */
    stats: { total: number; active: number; blocked: number };
    filters: QueryParams;
    options: RecipeOptions;
}

export default function RecipesIndex({ recipes, stats, filters, options }: RecipesIndexProps) {
    const { currency } = usePage<PageProps>().props.app;
    const [removing, setRemoving] = useState<RecipeRow | null>(null);
    const { values, set, apply, reset } = useFilters(route('recipe.index'), {
        search: filters.search ?? '',
        active: filters.active ?? '1',
        group: filters.group ?? '',
    });

    const choose = (key: keyof typeof values, value: string) => {
        set(key, value);
        apply({ [key]: value });
    };

    const search = (event: FormEvent) => {
        event.preventDefault();
        apply();
    };

    const groupLabel = (key: string) => options.customerGroups.find((group) => group.value === key)?.label ?? key;
    const tierLabel = (key: string | null) => options.priceTiers.find((tier) => tier.value === key)?.label;
    const serveLabel = (key: string) => options.serves.find((serve) => serve.value === key)?.label ?? key;
    /** "Fruit tea · " in front of how it is served; nothing when the kind isn't set. */
    const kindLabel = (key: string | null) => {
        const label = options.categories.find((category) => category.value === key)?.label;
        return label ? `${label} \u00b7 ` : '';
    };
    const filtered = Boolean(filters.search || filters.group || filters.active === 'blocked');

    return (
        <AppLayout title="Drinks">
            <SurfacePage>
                <PageHeader
                    crumbs={[{ label: 'Home', href: '/index' }, { label: 'Admin' }, { label: 'Drinks' }]}
                    title="Drinks"
                    lede="Drinks made from catalogue products and tagged with who they suit. Product suggestions show them as ways to use a product, and products without tags of their own take them from their drinks."
                    actions={
                        <>
                            <Link href={route('recipe.areaRules')} className="rd-btn rd-btn--lg">
                                <i className="mdi mdi-map-marker-radius-outline" aria-hidden="true" />
                                Area rules
                            </Link>
                            <Link href={route('recipe.create')} className="rd-btn rd-btn--primary rd-btn--lg">
                                <i className="mdi mdi-plus" aria-hidden="true" />
                                Add drink
                            </Link>
                        </>
                    }
                />

                <section className="rd-panel rd-panel--flush prod-summary" aria-label="Drinks summary">
                    <div className="prod-summary__cell">
                        <span className="prod-summary__label">Active drinks</span>
                        <span className="prod-summary__value">
                            {stats.active} <span className="rd-kpi__of">of {stats.total}</span>
                        </span>
                    </div>
                    <div className="prod-summary__cell">
                        <span className="prod-summary__label">Not shown in suggestions</span>
                        <span className="prod-summary__value">{stats.blocked}</span>
                    </div>
                </section>

                <section className="rd-panel rd-panel--flush prod-list" aria-label="Drinks">
                    <form className="prod-list__toolbar" role="search" onSubmit={search}>
                        <label className="rd-search">
                            <i className="mdi mdi-magnify" aria-hidden="true" />
                            <input
                                type="search"
                                className="rd-input"
                                aria-label="Search drinks"
                                placeholder="Search by name"
                                value={values.search}
                                onChange={(event) => set('search', event.target.value)}
                            />
                        </label>
                        {/* A select, not tabs: all eight customer groups fit at any width. */}
                        <SearchSelect
                            compact
                            ariaLabel="Main customers"
                            className="prod-list__category"
                            clearable={false}
                            menuMinWidth={260}
                            options={[{ value: '', label: 'All customers' }, ...options.customerGroups]}
                            value={values.group}
                            onChange={(value) => choose('group', value)}
                        />
                        <Segmented<Status>
                            label="Status"
                            value={values.active as Status}
                            onChange={(value) => choose('active', value)}
                            options={[
                                { value: '1', label: `Active ${stats.active}` },
                                ...(stats.blocked > 0 || values.active === 'blocked'
                                    ? [{ value: 'blocked' as const, label: `Not suggested ${stats.blocked}` }]
                                    : []),
                                { value: '0', label: `Inactive ${stats.total - stats.active}` },
                                { value: 'all', label: `All ${stats.total}` },
                            ]}
                        />
                    </form>

                    <div className="rd-scroll">
                        <table className="rd-table rd-table--stack prod-table rcp-table">
                            <thead>
                                <tr>
                                    <th scope="col">Drink</th>
                                    <th scope="col">Main customers</th>
                                    <th scope="col">Price level</th>
                                    <th scope="col" className="num">
                                        Cost per serve ({currency})
                                    </th>
                                    <th scope="col">Status</th>
                                    <th scope="col" className="num">
                                        <span className="visually-hidden">Actions</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {recipes.map((recipe) => (
                                    <tr key={recipe.id} className={clsx(!recipe.is_active && 'is-inactive')}>
                                        <td className="rd-cell-main">
                                            <div className="prod-table__name">
                                                <Link href={route('recipe.view', recipe.id)}>{recipe.name}</Link>
                                                <span className="prod-table__sub">
                                                    {kindLabel(recipe.category)}
                                                    {serveLabel(recipe.serve)} &middot;{' '}
                                                    {recipe.ingredients.map((ingredient) => ingredient.name).join(', ')}
                                                    {!recipe.is_halal && (
                                                        <span className="rd-chip rd-chip--serious rcp-table__halal">
                                                            Not halal
                                                        </span>
                                                    )}
                                                </span>
                                            </div>
                                        </td>
                                        <td data-label="Main customers">
                                            {recipe.customer_groups.length
                                                ? recipe.customer_groups.map(groupLabel).join(', ')
                                                : 'Any'}
                                        </td>
                                        <td data-label="Price level" className="text-nowrap">
                                            {tierLabel(recipe.price_tier) ?? 'Any'}
                                        </td>
                                        <td className="num" data-label={`Cost per serve (${currency})`}>
                                            {formatMoney(recipe.cost_per_serve)}
                                        </td>
                                        <td data-label="Status">
                                            {recipe.is_active && recipe.not_suggested ? (
                                                <span className="rcp-table__status">
                                                    <span className="rd-chip rd-chip--serious">
                                                        <span className="rd-dot" />
                                                        Not suggested
                                                    </span>
                                                    <span className="rcp-table__why">{recipe.not_suggested}</span>
                                                </span>
                                            ) : recipe.is_active ? (
                                                <span className="rd-chip rd-chip--good">
                                                    <span className="rd-dot" />
                                                    Active
                                                </span>
                                            ) : (
                                                <span className="rd-chip">
                                                    <span className="rd-dot rd-dot--hollow" />
                                                    Inactive
                                                </span>
                                            )}
                                        </td>
                                        <td className="rd-col-actions">
                                            <div className="prod-table__actions">
                                                <Link
                                                    href={route('recipe.edit', recipe.id)}
                                                    className="rd-btn rd-btn--icon"
                                                    aria-label={`Edit ${recipe.name}`}
                                                    title="Edit"
                                                >
                                                    <i className="mdi mdi-pencil-outline" aria-hidden="true" />
                                                </Link>
                                                {recipe.is_active ? (
                                                    <button
                                                        type="button"
                                                        className="rd-btn rd-btn--icon rd-btn--icon-danger"
                                                        aria-label={`Remove ${recipe.name}`}
                                                        title="Remove"
                                                        onClick={() => setRemoving(recipe)}
                                                    >
                                                        <i className="mdi mdi-delete-outline" aria-hidden="true" />
                                                    </button>
                                                ) : (
                                                    <button
                                                        type="button"
                                                        className="rd-btn rd-btn--icon rd-btn--icon-good"
                                                        aria-label={`Make ${recipe.name} active again`}
                                                        title="Make active again"
                                                        onClick={() =>
                                                            router.post(
                                                                route('recipe.activate', recipe.id),
                                                                {},
                                                                { preserveScroll: true },
                                                            )
                                                        }
                                                    >
                                                        <i className="mdi mdi-restore" aria-hidden="true" />
                                                    </button>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                                {recipes.length === 0 && (
                                    <tr>
                                        <td colSpan={7} className="text-center py-5 rd-muted">
                                            {filtered ? (
                                                <>
                                                    No drinks match.{' '}
                                                    <button
                                                        type="button"
                                                        className="btn btn-link p-0 align-baseline"
                                                        onClick={reset}
                                                    >
                                                        Clear the filters
                                                    </button>
                                                </>
                                            ) : (
                                                <>
                                                    No drinks yet.{' '}
                                                    <Link href={route('recipe.create')}>Add the first one</Link>.
                                                </>
                                            )}
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="prod-list__foot">
                        <span>{pluralize(recipes.length, 'drink')}</span>
                    </div>
                </section>

                <Dialog
                    show={removing !== null}
                    onHide={() => setRemoving(null)}
                    title={removing ? `Remove ${removing.name}?` : ''}
                    icon="mdi-delete-outline"
                    tone="critical"
                    footer={
                        <>
                            <button type="button" className="rd-btn rd-btn--quiet" onClick={() => setRemoving(null)}>
                                Keep it
                            </button>
                            <button
                                type="button"
                                className="rd-btn rd-btn--danger"
                                onClick={() => {
                                    if (removing) {
                                        router.post(
                                            route('recipe.delete'),
                                            { id: removing.id },
                                            { onFinish: () => setRemoving(null) },
                                        );
                                    }
                                }}
                            >
                                Remove
                            </button>
                        </>
                    }
                >
                    <p>If reps have answered on it, it is deactivated instead of deleted, so their answers keep it.</p>
                </Dialog>
            </SurfacePage>
        </AppLayout>
    );
}

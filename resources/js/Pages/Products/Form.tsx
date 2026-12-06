import type { FormDataKeys, FormDataValues } from '@inertiajs/core';
import { Link, useForm, usePage } from '@inertiajs/react';
import clsx from 'clsx';
import { useMemo, useState, type FormEvent, type ReactNode } from 'react';
import { MultiSearchSelect } from '@/Components/form/SearchSelect';
import { Choices } from '@/Components/surface/Choices';
import { MultiChoices } from '@/Components/surface/MultiChoices';
import PageHeader from '@/Components/surface/PageHeader';
import SurfacePage from '@/Components/surface/SurfacePage';
import { useUnsavedChanges } from '@/hooks/useUnsavedChanges';
import AppLayout from '@/Layouts/AppLayout';
import { formatMoney, formatNumber, pluralize, truncate } from '@/lib/format';
import type { PageProps } from '@/types';
import type { CategoryOption, Product, ProductTagOptions } from '@/types/catalogue';
import { drinksStopped } from './Partials/RetireDialog';

interface ProductFormProps {
    /** A product without an id is a new one. */
    product: Product;
    categories: CategoryOption[];
    /** Units in use, plus the usual ones. */
    units: string[];
    options: ProductTagOptions;
}

interface FieldProps {
    id?: string;
    label: ReactNode;
    required?: boolean;
    hint?: ReactNode;
    error?: string;
    children: ReactNode;
}

function Field({ id, label, required, hint, error, children }: FieldProps) {
    return (
        <div className="rd-field">
            <label className="rd-field__label" htmlFor={id}>
                {label}
                {required && (
                    <span className="rd-field__required" aria-hidden="true">
                        {' '}
                        *
                    </span>
                )}
            </label>
            {children}
            {error ? (
                <span className="rd-field__error" id={id ? `${id}-error` : undefined}>
                    {error}
                </span>
            ) : (
                hint && <span className="rd-field__hint">{hint}</span>
            )}
        </div>
    );
}

function Section({ title, intro, children }: { title: string; intro: string; children: ReactNode }) {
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

export default function ProductForm({ product, categories, units, options }: ProductFormProps) {
    const { currency } = usePage<PageProps>().props.app;
    const isNew = !product.id;
    // Turning it off here skips the retire dialog, so the switch's hint says what it does to suggestions.
    const drinkCount = product.drinks?.length ?? 0;
    const stopped = drinksStopped(product.drinks ?? []);
    const form = useForm({
        sku: product.sku ?? '',
        name: product.name ?? '',
        category: product.category ?? '',
        unit: product.unit ?? '',
        unit_price: product.unit_price?.toString() ?? '',
        description: product.description ?? '',
        is_active: product.is_active,
        is_halal: product.is_halal === null || product.is_halal === undefined ? '' : product.is_halal ? '1' : '0',
        base_monthly_qty: product.base_monthly_qty?.toString() ?? '',
        outlet_types: (product.outlet_types ?? []).map(String),
        customer_groups: product.customer_groups ?? [],
        price_tier: product.price_tier ?? '',
        // Typed as one line, sent as a list.
        applications: (product.applications ?? []).join(', '),
        menu_tags: product.menu_tags ?? [],
        complements: (product.complements ?? []).map(String),
    });
    const { data, post, processing, errors, transform, isDirty } = form;

    useUnsavedChanges(isDirty, product.name ?? undefined);

    // Editing a field clears its error from the last save.
    const setData = <K extends FormDataKeys<typeof data>>(field: K, value: FormDataValues<typeof data, K>) => {
        form.setData(field, value);
        form.clearErrors(field);
    };

    // What it can go with, by category, as on the order form.
    const productGroups = useMemo(() => {
        const map = new Map<string, { value: string; label: string }[]>();
        options.products.forEach((other) => {
            const key = other.category ?? 'Uncategorised';
            map.set(key, [...(map.get(key) ?? []), { value: String(other.value), label: other.label }]);
        });

        return [...map.entries()].map(([label, items]) => ({ label, options: items }));
    }, [options.products]);
    const fromDrinks =
        drinkCount > 0 ? ` Left empty, it is taken from the ${pluralize(drinkCount, 'drink')} it goes into.` : '';
    const tagErrors = errors as Record<string, string | undefined>;
    const firstError = (field: string) =>
        tagErrors[field] ?? Object.entries(tagErrors).find(([key]) => key.startsWith(`${field}.`))?.[1];

    const categoryNames = categories.map((category) => category.name);
    const [newCategory, setNewCategory] = useState(data.category !== '' && !categoryNames.includes(data.category));
    const customUnit = units.includes(data.unit) ? '' : data.unit;
    const range = categories.find((category) => category.name === data.category);

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const submitter = (event.nativeEvent as SubmitEvent).submitter as HTMLButtonElement | null;
        const addAnother = isNew && submitter?.value === 'another';
        transform((form) => ({
            ...form,
            add_another: addAnother,
            applications: form.applications
                .split(',')
                .map((word) => word.trim())
                .filter(Boolean),
        }));
        post(isNew ? route('product.store') : route('product.update', product.id!));
    };

    const pickCategory = (name: string) => {
        setNewCategory(false);
        setData('category', data.category === name ? '' : name);
    };

    const title = isNew ? 'Add product' : `Edit ${product.name}`;
    const backHref = isNew ? route('product.index') : route('product.view', product.id!);

    return (
        <AppLayout title={isNew ? 'Add product' : `Edit ${product.name}`}>
            <SurfacePage>
                <PageHeader
                    crumbs={[
                        { label: 'Home', href: '/index' },
                        { label: 'Admin' },
                        { label: 'Products', href: route('product.index') },
                        ...(isNew ? [] : [{ label: product.name ?? '', href: route('product.view', product.id!) }]),
                        { label: isNew ? 'Add product' : 'Edit' },
                    ]}
                    title={title}
                    lede={
                        isNew
                            ? "An active product shows up on the reps' order form straight away."
                            : 'Changes apply to new orders. Orders already recorded keep their price and lines.'
                    }
                />

                <div className="rd-grid">
                    <form className="rd-panel rd-panel--flush rd-span-8 prod-form" onSubmit={submit} noValidate>
                        <Section title="Identity" intro="How reps find the product and how it prints on orders.">
                            <div className="prod-form__pair">
                                <Field
                                    id="sku"
                                    label="SKU"
                                    required
                                    error={errors.sku}
                                    hint="Letters, numbers and dashes. Saved in capitals."
                                >
                                    <input
                                        id="sku"
                                        className={clsx('rd-input rd-input--mono', errors.sku && 'is-invalid')}
                                        maxLength={50}
                                        required
                                        autoComplete="off"
                                        spellCheck={false}
                                        value={data.sku}
                                        aria-invalid={Boolean(errors.sku)}
                                        aria-describedby={errors.sku ? 'sku-error' : undefined}
                                        onChange={(event) => setData('sku', event.target.value.toUpperCase())}
                                    />
                                </Field>
                                <Field id="name" label="Name" required error={errors.name} hint="Up to 150 characters">
                                    <input
                                        id="name"
                                        className={clsx('rd-input', errors.name && 'is-invalid')}
                                        maxLength={150}
                                        required
                                        value={data.name}
                                        aria-invalid={Boolean(errors.name)}
                                        aria-describedby={errors.name ? 'name-error' : undefined}
                                        onChange={(event) => setData('name', event.target.value)}
                                    />
                                </Field>
                            </div>
                        </Section>

                        <Section
                            title="Category and unit"
                            intro="Categories group the catalogue and the sales figures. The unit is what one quantity means on an order."
                        >
                            <fieldset>
                                <legend>Category</legend>
                                <div className="rd-choices">
                                    {categories.map((category) => (
                                        <button
                                            key={category.name}
                                            type="button"
                                            className="rd-choice"
                                            aria-pressed={!newCategory && data.category === category.name}
                                            onClick={() => pickCategory(category.name)}
                                        >
                                            {category.name}
                                        </button>
                                    ))}
                                    <button
                                        type="button"
                                        className="rd-choice rd-choice--add"
                                        aria-pressed={newCategory}
                                        onClick={() => {
                                            setNewCategory(true);
                                            if (categoryNames.includes(data.category)) setData('category', '');
                                        }}
                                    >
                                        <i className="mdi mdi-plus" aria-hidden="true" />
                                        New category
                                    </button>
                                </div>
                                {newCategory && (
                                    <Field id="category" label="New category name" error={errors.category}>
                                        <input
                                            id="category"
                                            className={clsx('rd-input', errors.category && 'is-invalid')}
                                            maxLength={50}
                                            placeholder="e.g. Pastries"
                                            autoFocus={data.category === ''}
                                            value={data.category}
                                            onChange={(event) => setData('category', event.target.value)}
                                        />
                                    </Field>
                                )}
                                {!newCategory && data.category === '' && (
                                    <span className="rd-field__hint">
                                        Optional. Without one it is listed as Uncategorised.
                                    </span>
                                )}
                            </fieldset>

                            <fieldset>
                                <legend>
                                    Unit{' '}
                                    <span className="rd-field__required" aria-hidden="true">
                                        *
                                    </span>
                                </legend>
                                <div className="rd-choices">
                                    {units.map((unit) => (
                                        <button
                                            key={unit}
                                            type="button"
                                            className="rd-choice rd-choice--square"
                                            aria-pressed={data.unit === unit}
                                            onClick={() => setData('unit', unit)}
                                        >
                                            {unit}
                                        </button>
                                    ))}
                                    <input
                                        className={clsx('rd-input rd-input--sm', errors.unit && 'is-invalid')}
                                        style={{ width: 130 }}
                                        aria-label="Another unit"
                                        placeholder="Other…"
                                        maxLength={20}
                                        value={customUnit}
                                        onChange={(event) => setData('unit', event.target.value)}
                                    />
                                </div>
                                {errors.unit && <span className="rd-field__error">{errors.unit}</span>}
                            </fieldset>
                        </Section>

                        <Section
                            title="Price"
                            intro="Orders keep the price they were recorded at, so changing it later leaves past orders alone."
                        >
                            <Field
                                id="unit_price"
                                label="Unit price"
                                required
                                error={errors.unit_price}
                                hint={
                                    range &&
                                    `${range.name} ${range.count === 1 ? 'sells' : 'sell'} for ${currency} ${formatMoney(range.min_price)}${
                                        range.max_price !== range.min_price
                                            ? ` to ${currency} ${formatMoney(range.max_price)}`
                                            : ''
                                    } today (${pluralize(range.count, 'product')}).`
                                }
                            >
                                <div className={clsx('rd-affix', errors.unit_price && 'is-invalid')}>
                                    <span className="rd-affix__start">{currency}</span>
                                    <input
                                        id="unit_price"
                                        type="number"
                                        inputMode="decimal"
                                        step="0.01"
                                        min="0"
                                        required
                                        value={data.unit_price}
                                        aria-invalid={Boolean(errors.unit_price)}
                                        aria-describedby={errors.unit_price ? 'unit_price-error' : undefined}
                                        onChange={(event) => setData('unit_price', event.target.value)}
                                    />
                                    <span className="rd-affix__end">per {data.unit || 'unit'}</span>
                                </div>
                            </Field>
                        </Section>

                        <Section title="Description" intro="Optional. Reps read it when they pitch the product.">
                            <Field id="description" label="Description" error={errors.description}>
                                <textarea
                                    id="description"
                                    className={clsx('rd-input', errors.description && 'is-invalid')}
                                    rows={4}
                                    maxLength={2000}
                                    value={data.description}
                                    onChange={(event) => setData('description', event.target.value)}
                                />
                                <span className="prod-form__counter">
                                    {formatNumber(data.description.length)} / 2,000
                                </span>
                            </Field>
                        </Section>

                        <Section
                            title="Halal and quantity"
                            intro="Optional. Halal-only outlets are only offered halal products, and a suggestion starts its order at the monthly quantity."
                        >
                            <Choices
                                legend="Halal?"
                                hint="A drink is halal only when every product in it is."
                                options={[
                                    { value: '1', label: 'Yes' },
                                    { value: '0', label: 'No' },
                                ]}
                                value={data.is_halal}
                                error={errors.is_halal}
                                onChange={(value) => setData('is_halal', value)}
                            />
                            <Field
                                id="base_monthly_qty"
                                label="Typical monthly quantity"
                                error={errors.base_monthly_qty}
                                hint={`For an outlet of about 50 seats, in ${data.unit || 'units'}. Scaled to each outlet's size.`}
                            >
                                <input
                                    id="base_monthly_qty"
                                    type="number"
                                    min={0}
                                    step="any"
                                    className={clsx('rd-input', errors.base_monthly_qty && 'is-invalid')}
                                    style={{ maxWidth: 200 }}
                                    value={data.base_monthly_qty}
                                    onChange={(event) => setData('base_monthly_qty', event.target.value)}
                                />
                            </Field>
                        </Section>

                        <Section
                            title="Product suggestions"
                            intro="Who the product suits and what it is used for, so Ronda can suggest it to the right outlets. Anything left empty counts as any."
                        >
                            <MultiChoices
                                legend="Types of outlet"
                                hint={`The outlets it suits.${fromDrinks}`}
                                options={options.outletTypes.map((type) => ({
                                    value: String(type.value),
                                    label: type.label,
                                }))}
                                value={data.outlet_types}
                                error={firstError('outlet_types')}
                                onChange={(value) => setData('outlet_types', value)}
                            />
                            <MultiChoices
                                legend="Main customers"
                                hint={`Whose orders it serves.${fromDrinks}`}
                                options={options.customerGroups}
                                value={data.customer_groups}
                                error={firstError('customer_groups')}
                                onChange={(value) => setData('customer_groups', value)}
                            />
                            <Choices
                                legend="Price level"
                                hint="Leave it empty when the product suits any price level, like milk."
                                options={options.priceTiers}
                                value={data.price_tier}
                                error={errors.price_tier}
                                onChange={(value) => setData('price_tier', data.price_tier === value ? '' : value)}
                            />
                            <Field
                                id="applications"
                                label="Used for"
                                error={firstError('applications')}
                                hint={`Words that name menu items it goes into, separated by commas: croissant, burger, latte.${drinkCount > 0 ? ' The drinks it goes into count already.' : ''}`}
                            >
                                <input
                                    id="applications"
                                    type="text"
                                    className={clsx('rd-input', firstError('applications') && 'is-invalid')}
                                    value={data.applications}
                                    onChange={(event) => setData('applications', event.target.value)}
                                />
                            </Field>
                            <MultiChoices
                                legend="Suits menus with"
                                hint="For products a whole menu needs, like cups for drinks or takeaway boxes for food."
                                options={options.menuTags}
                                value={data.menu_tags}
                                error={firstError('menu_tags')}
                                onChange={(value) => setData('menu_tags', value)}
                            />
                            <div className="rd-field">
                                <label className="rd-field__label" htmlFor="complements">
                                    Goes with
                                </label>
                                <MultiSearchSelect
                                    id="complements"
                                    options={[]}
                                    groups={productGroups}
                                    placeholder="Choose products"
                                    invalid={Boolean(firstError('complements'))}
                                    value={data.complements}
                                    onChange={(value) => setData('complements', value)}
                                />
                                {firstError('complements') ? (
                                    <span className="rd-field__error">{firstError('complements')}</span>
                                ) : (
                                    <span className="rd-field__hint">
                                        An outlet that buys one of these is a good fit for this product.
                                    </span>
                                )}
                            </div>
                        </Section>

                        <Section
                            title="Availability"
                            intro="Turn it off to stop offering a product without losing its history."
                        >
                            <div className="prod-form__availability">
                                <button
                                    id="is_active"
                                    type="button"
                                    role="switch"
                                    className="rd-switch"
                                    aria-checked={data.is_active}
                                    aria-describedby="is_active-help"
                                    onClick={() => setData('is_active', !data.is_active)}
                                />
                                <div>
                                    <label htmlFor="is_active">{data.is_active ? 'Active' : 'Inactive'}</label>
                                    <p id="is_active-help">
                                        {data.is_active
                                            ? `Offered on the order form.${drinkCount > 0 ? ` Goes into ${pluralize(drinkCount, 'active drink')}.` : ''}`
                                            : `Hidden from the order form. Past orders keep it.${stopped ? ` ${stopped}` : ''}`}
                                    </p>
                                </div>
                            </div>
                        </Section>

                        <div className="prod-form__foot">
                            <Link href={backHref} className="rd-btn rd-btn--quiet rd-btn--lg">
                                Cancel
                            </Link>
                            <span className="flex-grow-1" />
                            {isNew && (
                                <button
                                    type="submit"
                                    value="another"
                                    className="rd-btn rd-btn--lg"
                                    disabled={processing}
                                >
                                    Save and add another
                                </button>
                            )}
                            <button
                                type="submit"
                                value="save"
                                className="rd-btn rd-btn--primary rd-btn--lg"
                                disabled={processing}
                            >
                                {processing && <span className="spinner-border spinner-border-sm" aria-hidden="true" />}
                                {isNew ? 'Save product' : 'Save changes'}
                            </button>
                        </div>
                    </form>

                    <aside className="rd-span-4 d-flex flex-column gap-4">
                        <section className="rd-panel" aria-labelledby="preview-title">
                            <div>
                                <h2 id="preview-title" className="rd-panel__title">
                                    Preview
                                </h2>
                                <p className="rd-panel__sub">How reps see it on the order form in the mobile app</p>
                            </div>
                            <div className="prod-preview" aria-hidden="true">
                                <div className="prod-preview__bar">
                                    <span className="fw-semibold">New order</span>
                                    <span>{data.category || 'Uncategorised'}</span>
                                </div>
                                <div className="prod-preview__card">
                                    <div className="prod-preview__top">
                                        <div className="d-flex flex-column gap-1" style={{ minWidth: 0 }}>
                                            <span
                                                className={clsx(
                                                    'prod-preview__name',
                                                    !data.name && 'prod-preview__placeholder',
                                                )}
                                            >
                                                {data.name || 'Product name'}
                                            </span>
                                            <span className="rd-mono rd-muted">{data.sku || 'SKU'}</span>
                                        </div>
                                        <span className="prod-preview__price">
                                            {currency} {formatMoney(data.unit_price || 0)}
                                            <small> / {data.unit || 'unit'}</small>
                                        </span>
                                    </div>
                                    {data.description && (
                                        <p className="prod-preview__description">{truncate(data.description, 120)}</p>
                                    )}
                                    <div className="prod-preview__qty">
                                        Quantity
                                        <span className="prod-preview__stepper">
                                            <span>−</span>
                                            <span>1</span>
                                            <span>+</span>
                                        </span>
                                    </div>
                                </div>
                            </div>
                            {!data.is_active && (
                                <p className="rd-status rd-status--serious">
                                    <i className="mdi mdi-eye-off-outline" aria-hidden="true" />
                                    Inactive products don&apos;t appear on the order form.
                                </p>
                            )}
                        </section>

                        <section className="rd-panel" aria-labelledby="after-title">
                            <h2 id="after-title" className="rd-panel__title">
                                {isNew ? 'After you save' : 'Good to know'}
                            </h2>
                            <ul className="rd-checks">
                                {isNew ? (
                                    <>
                                        <li>
                                            <i className="mdi mdi-check is-good" aria-hidden="true" />
                                            Reps can add it to orders straight away
                                            {!data.is_active && ' once it is active'}
                                        </li>
                                        <li>
                                            <i className="mdi mdi-tag-outline is-info" aria-hidden="true" />
                                            {data.category
                                                ? `It is listed under ${data.category} in the catalogue and sales figures`
                                                : 'Without a category it is listed as Uncategorised'}
                                        </li>
                                    </>
                                ) : (
                                    <>
                                        <li>
                                            <i className="mdi mdi-receipt is-info" aria-hidden="true" />
                                            {(product.order_lines_count ?? 0) > 0
                                                ? `It is on ${pluralize(product.order_lines_count ?? 0, 'order line')}. Those keep the price they were recorded at.`
                                                : 'It has not been ordered yet.'}
                                        </li>
                                    </>
                                )}
                            </ul>
                        </section>
                    </aside>
                </div>
            </SurfacePage>
        </AppLayout>
    );
}

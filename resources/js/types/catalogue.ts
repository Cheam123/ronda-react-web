/** A product as App\Http\Resources\Catalogue\ProductResource sends it: what admin manages. */
export interface Product {
    id: number | null;
    sku: string | null;
    name: string | null;
    category: string | null;
    unit: string | null;
    unit_price: number | null;
    is_halal?: boolean | null;
    description: string | null;
    is_active: boolean;
    /** Present when the list counted it. */
    order_lines_count?: number;
}

/** A row of the catalogue list: the product and how it sold (ProductController::index). */
export interface ProductRow extends Product {
    id: number;
    sku: string;
    name: string;
    unit: string;
    unit_price: number;
    order_lines_count: number;
    /** Quantity and value on confirmed orders, last 30 days. */
    sold_qty: number;
    sold_value: number;
    /** Outlets that ordered it in the last 30 days. */
    outlets: number;
    /** Active, in the catalogue 90 days, and not ordered in that time. */
    stale: boolean;
}

/** Products per category, for the catalogue tabs (null: no category). */
export interface CategoryCount {
    name: string | null;
    count: number;
}

/** A category offered on the product form, with its price range. */
export interface CategoryOption {
    name: string;
    count: number;
    min_price: number;
    max_price: number;
}

/** Precision and recall of one way of picking products (ProductCheck). */
export interface CheckScores {
    precision: number | null;
    recall: number | null;
}

/** How well product suggestions find what outlets order, offline (ProductCheck on the server). */
export interface ProductCheckResult {
    checked_at: string;
    version: number;
    draft: boolean;
    k: number;
    outlets: number;
    engine: CheckScores;
    /** The same suggestions without the match part; missing from checks run before it existed. */
    no_match?: CheckScores;
    popularity: CheckScores;
    random: CheckScores;
    match?: { outlets: number; changed: number | null };
    area: { outlets: number; changed: number | null };
    variety: { products: number; active: number; top: { name: string; outlets: number; share: number }[] };
}

/** The funnel and rates for a set of suggestions (SuggestionPerformance::totals). */
export interface SuggestionTotals {
    suggested: number;
    answered: number;
    pitched: number;
    interested: number;
    not_applicable: number;
    follow_up: number;
    purchased: number;
    direct: number;
    /** Pitched, but still inside the purchase window. */
    waiting: number;
    pitch_rate: number | null;
    acceptance: number | null;
    interest_rate: number | null;
    not_applicable_rate: number | null;
    conversion: number | null;
}

/** Admin > Product suggestions, view only (SuggestionPerformance::report). */
export interface SuggestionReport {
    totals: SuggestionTotals;
    reasons: { label: string; count: number; share: number }[];
    by_product: (SuggestionTotals & { product_id: number; name: string; category: string | null })[];
    by_category: (SuggestionTotals & { category: string; label: string })[];
    by_type: (SuggestionTotals & { type: number | null; label: string })[];
    improve: { product_id: number; name: string; kind: string; title: string; detail: string }[];
    /** Active products Ronda can't suggest yet: what they are for hasn't been worked out. */
    unknown: { id: number; name: string }[];
    window_days: number;
}

/** The settings version in use (ProductSuggestionController::versionSummary). */
export interface SuggestionVersionSummary {
    id: number;
    number: number;
    note: string;
    by: string | null;
    date_label: string;
}

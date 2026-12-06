/** A product as App\Http\Resources\Catalogue\ProductResource sends it. */
export interface Product {
    id: number | null;
    sku: string | null;
    name: string | null;
    category: string | null;
    unit: string | null;
    unit_price: number | null;
    is_halal?: boolean | null;
    base_monthly_qty?: number | null;
    description: string | null;
    is_active: boolean;
    /** Present when the list counted it. */
    order_lines_count?: number;
    /** Active drinks that use it, by name: retiring it stops them being suggested. Present when loaded. */
    drinks?: string[];
    /** Every drink that uses it, retired ones too; any keeps it from being deleted. Present when counted. */
    recipes_count?: number;
    /** Suggestion tags. An empty list means "from its drinks", or any. */
    outlet_types?: number[];
    customer_groups?: string[];
    price_tier?: string | null;
    /** Words naming menu items it is used in. */
    applications?: string[];
    /** Menus it suits as a whole (drinks, hot_drinks, iced_drinks, espresso, food). */
    menu_tags?: string[];
    /** Ids of products it goes with. */
    complements?: number[];
}

/** The choices for a product's suggestion tags (ProductController::tagOptions). */
export interface ProductTagOptions {
    customerGroups: { value: string; label: string }[];
    outletTypes: { value: number; label: string }[];
    priceTiers: { value: string; label: string }[];
    menuTags: { value: string; label: string }[];
    products: { value: number; label: string; category: string | null }[];
}

/** A row of the catalogue list: the product and how it sold (ProductController::index). */
export interface ProductRow extends Product {
    id: number;
    sku: string;
    name: string;
    unit: string;
    unit_price: number;
    order_lines_count: number;
    drinks: string[];
    recipes_count: number;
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

/** One product in a drink, per serve (RecipeController::present). */
export interface RecipeIngredient {
    product_id: number;
    name: string | null;
    unit: string | null;
    unit_price: number;
    is_halal: boolean | null;
    is_active: boolean;
    /** Per serve, in the product's unit (0.018 of a kg). */
    quantity: number;
    /** How a person reads it ("18 g"). */
    amount_label: string | null;
}

/** A drink made from catalogue products (RecipeController::present). */
export interface Recipe {
    id: number | null;
    name: string | null;
    slug: string | null;
    /** Other names a menu may use for it. */
    aliases: string[];
    /** The kind of drink (a key of RecipeOptions.categories). */
    category: string | null;
    description: string | null;
    serve: 'hot' | 'iced' | 'either';
    /** Business category ids. Empty means any. */
    outlet_types: number[];
    /** Customer group keys (area kinds). Empty means any. */
    customer_groups: string[];
    price_tier: string | null;
    is_active: boolean;
    /** Why product suggestions can't show an active drink as a use ("Decaf Blend is inactive"); null when they can. */
    not_suggested: string | null;
    /** Most outlets already serve it. Only the demo menus use this now. */
    everyday: boolean;
    /** Halal only when every ingredient is. */
    is_halal: boolean;
    cost_per_serve: number;
    ingredients: RecipeIngredient[];
}

/** A row of the drinks list. */
export interface RecipeRow extends Recipe {
    id: number;
    name: string;
    /** Outlets whose current menu has it. */
    on_menus: number;
}

/** Choices the drink pages offer. */
export interface RecipeOptions {
    serves: { value: string; label: string }[];
    categories: { value: string; label: string }[];
    customerGroups: { value: string; label: string }[];
    outletTypes: { value: number; label: string }[];
    priceTiers: { value: string; label: string }[];
    typeLabels: Record<number, string>;
}

/** One area type's rule on Admin > Drinks > Area rules (AreaRuleController::index()). */
export interface AreaRuleRow {
    kind: string;
    /** The area type's name, e.g. "University". */
    label: string;
    /** Its customer group, e.g. "Students". */
    customers: string | null;
    /** The kinds of place that make it up, in words. */
    places: string[];
    categories: string[];
    price_tiers: string[];
    note: string;
}

/** How the area is scored, from config ife.recommendation.area. */
export interface AreaScoring {
    radius: number;
    decay: number;
    /** Percent of the weighted places for Present and Some presence. */
    present: number;
    some: number;
}

/** A product offered as an ingredient on the drink form. */
export interface IngredientOption {
    value: number;
    label: string;
    category: string | null;
    unit: string;
    unit_price: number;
    is_halal: boolean | null;
    /** False only for a retired product the drink already uses: it stays on its line but can't be picked again. */
    is_active: boolean;
}

/** An IFE area as App\Http\Resources\Catalogue\IfeAreaResource sends it. */
export interface IfeArea {
    id: number;
    area: string;
    description: string | null;
    leads_count: number;
    reports_count: number;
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
    popularity: CheckScores;
    random: CheckScores;
    area: { outlets: number; changed: number | null };
    variety: { products: number; active: number; top: { name: string; outlets: number; share: number }[] };
}

/** The funnel and rates for a set of suggestions (SuggestionPerformance::totals). */
export interface SuggestionTotals {
    suggested: number;
    answered: number;
    pitched: number;
    interested: number;
    purchased: number;
    direct: number;
    /** Pitched, but still inside the purchase window. */
    waiting: number;
    pitch_rate: number | null;
    acceptance: number | null;
    interest_rate: number | null;
    conversion: number | null;
}

/** Admin > Products > Suggestion performance (SuggestionPerformance::report). */
export interface SuggestionReport {
    totals: SuggestionTotals;
    reasons: { label: string; count: number; share: number }[];
    by_product: (SuggestionTotals & { product_id: number; name: string; group: string | null })[];
    by_group: (SuggestionTotals & { group: string; label: string })[];
    by_type: (SuggestionTotals & { type: number | null; label: string })[];
    by_version: (SuggestionTotals & {
        id: number;
        number: number;
        note: string;
        by: string | null;
        date_label: string;
        current: boolean;
    })[];
    improve: { product_id: number; name: string; kind: string; title: string; detail: string }[];
    untagged: { id: number; name: string }[];
    window_days: number;
}

/** The settings product suggestions are worked out with. */
export interface SuggestionSettings {
    /** Group => part => weight. */
    weights: Record<string, Record<string, number>>;
    min_score: number;
    limit: number;
    window_days: number;
}

/** One version of the settings (ProductSuggestionController::versionSummary). */
export interface SuggestionVersionSummary {
    id: number;
    number: number;
    note: string;
    by: string | null;
    date_label: string;
    current: boolean;
    settings: SuggestionSettings;
}

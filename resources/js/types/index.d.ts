/**
 * Props every page receives from HandleInertiaRequests::share().
 */

export type Ability =
    | 'dashboard'
    | 'view_lead'
    | 'create_lead'
    | 'edit_lead'
    | 'manage_task'
    | 'add_task'
    | 'create_task'
    | 'ife_report'
    | 'manage_ife_report'
    | 'manage_user'
    | 'form_creation'
    | 'form_admin'
    | 'manage_product'
    | 'manage_area'
    | 'record_order'
    | 'manage_order'
    | 'system_health';

export interface AuthUser {
    id: number;
    name: string;
    email: string;
    gender: 'M' | 'F' | null;
    type: number;
    typeLabel: string;
}

/** The SweetAlert2 config the controllers queue with alert()->...; FlashMessages shows it as a toast. */
export interface FlashAlert {
    title?: string;
    text?: string;
    html?: string;
    icon?: string;
    [option: string]: unknown;
}

/** A form action held back until the next handler is picked (FormController). */
export interface NeedsAssignee {
    /** The step waiting for a handler. */
    name: string;
    /** Where to post again. */
    action: string;
    /** The original request's fields, replayed as they were. */
    fields: Record<string, string>;
}

export interface Flash {
    success: string | null;
    error: string | null;
    status: string | null;
    alert: FlashAlert | null;
    needsAssignee: NeedsAssignee | null;
}

/** The outlet map picker's settings (PlaceSearch::mapConfig()); null until the map key is set. */
export interface MapConfig {
    key: string;
    region: string;
    style: string;
    /** [lng, lat] the map opens on without a pin. */
    center: [number, number];
    /** Whether the server can search places. */
    search: boolean;
}

export interface SharedProps {
    app: {
        name: string;
        currency: string;
        map: MapConfig | null;
    };
    csrfToken: string;
    auth: {
        user: AuthUser | null;
        can: Partial<Record<Ability, boolean>>;
    };
    navigation: {
        formTaskCount: number;
    };
    flash: Flash;
    errors: Record<string, string>;
}

export type PageProps<T extends Record<string, unknown> = Record<string, unknown>> = T & SharedProps;

/** The header breadcrumb pieces the controllers pass as tmenu_part1..3. */
export interface BreadcrumbProps {
    tmenu_part1?: string;
    tmenu_part2?: string;
    tmenu_part3?: string;
}

/** A Laravel LengthAwarePaginator serialised by toArray(). */
export interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    from: number | null;
    to: number | null;
    total: number;
    links: PaginationLink[];
    path: string;
    first_page_url: string;
    last_page_url: string;
    next_page_url: string | null;
    prev_page_url: string | null;
}

export interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

/** A Laravel query string, as the controllers hand it back to filter forms. */
export type QueryParams = Record<string, string | undefined>;

export interface SelectOption<V extends string | number = string | number> {
    value: V;
    label: string;
    /** Listed but not choosable (native selects only). */
    disabled?: boolean;
    /** A muted note after the label in a SearchSelect's list ("RM 75.00 / kg"), not in the chosen value. */
    detail?: string;
}

/** The {status, message, data} envelope Controller::response_* returns. */
export interface ApiEnvelope<T = unknown> {
    status: 'ok' | 'error';
    message: string | null;
    data?: T;
    errors?: Record<string, string[]>;
    redirectTo?: string | null;
}

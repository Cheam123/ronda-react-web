/**
 * Number and text formatting shared by every page. Dates and times are in
 * lib/dates.ts, written the way the server writes them.
 */

const numberFormatters = new Map<number, Intl.NumberFormat>();

function formatterFor(decimals: number): Intl.NumberFormat {
    let formatter = numberFormatters.get(decimals);
    if (!formatter) {
        formatter = new Intl.NumberFormat('en-US', {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals,
        });
        numberFormatters.set(decimals, formatter);
    }
    return formatter;
}

/** PHP's number_format(): thousands separated, fixed decimals. */
export function formatNumber(value: number | string | null | undefined, decimals = 0): string {
    const number = Number(value ?? 0);
    return formatterFor(decimals).format(Number.isFinite(number) ? number : 0);
}

/** A money amount without the currency prefix: 1,234.50 */
export function formatMoney(value: number | string | null | undefined): string {
    return formatNumber(value, 2);
}

/** A money amount with its currency, as every page writes one: RM 1,234.50 */
export function money(value: number | string | null | undefined, currency: string): string {
    return `${currency} ${formatMoney(value)}`;
}

/** Stat-tile values: 1,284 / 12.9K / 4.2M */
export function compactNumber(value: number | string | null | undefined): string {
    const number = Number(value ?? 0);
    const trim = (n: number) => formatNumber(n, 1).replace(/\.0$/, '');

    if (number >= 1_000_000) return `${trim(number / 1_000_000)}M`;
    if (number >= 10_000) return `${trim(number / 1_000)}K`;
    return formatNumber(number);
}

/** A quantity without trailing zeros: 2.50 -> 2.5, 3.00 -> 3 */
export function formatQuantity(value: number | string | null | undefined): string {
    return formatNumber(value, 2).replace(/\.?0+$/, '');
}

/** "11 kg", "1 box", "4 boxes", "72 litres": short units (kg, ml…) never take an s. */
export function quantityWithUnit(quantity: number, unit: string | null | undefined): string {
    const amount = formatQuantity(quantity);
    if (!unit) return amount;
    if (quantity === 1 || /^(kg|g|mg|l|ml|pcs?)$/i.test(unit)) return `${amount} ${unit}`;

    return `${amount} ${/(s|x|ch|sh)$/.test(unit) ? `${unit}es` : `${unit}s`}`;
}

/** Laravel's Str::limit(): cut to `limit` characters and add an ellipsis. */
export function truncate(text: string | null | undefined, limit: number): string {
    if (!text) return '';
    return text.length > limit ? `${text.slice(0, limit).trimEnd()}...` : text;
}

/** "1 product" / "2 products" */
export function pluralize(count: number, singular: string, plural = `${singular}s`): string {
    return `${count} ${count === 1 ? singular : plural}`;
}

/** "400 m" under a kilometre (to the nearest 10 m), "1.2 km" from there. */
export function formatDistance(metres: number): string {
    if (metres < 1000) return `${Math.round(metres / 10) * 10} m`;
    const km = Math.round(metres / 100) / 10;
    return `${Number.isInteger(km) ? km : km.toFixed(1)} km`;
}

/** "a, b and c" */
export function listWords(words: string[]): string {
    if (words.length <= 1) return words.join('');
    return `${words.slice(0, -1).join(', ')} and ${words[words.length - 1]}`;
}

/** The text of an HTML fragment, for one-line previews of rich text. */
export function plainText(html: string | null | undefined): string {
    if (!html) return '';
    return (new DOMParser().parseFromString(html, 'text/html').body.textContent ?? '').replace(/\s+/g, ' ').trim();
}

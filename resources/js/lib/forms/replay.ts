/**
 * The files posted with the last form request on this page, kept so the
 * "Who fills in the next step?" dialog (AssigneePicker) can send them again.
 *
 * When submitting, or sending a part, starts a step whose person is picked at
 * that moment, the server saves nothing and flashes back the request's fields
 * so the dialog can post them again with the pick. Files cannot travel in a
 * flash, and a file input cannot be refilled, so without this the second post
 * went without its attachments.
 */

let last: { path: string; files: Record<string, File[]> } | null = null;

const pathOf = (url: string) => new URL(url, window.location.href).pathname;

export function rememberAttachments(action: string, files: Record<string, File[]>): void {
    last = Object.keys(files).length > 0 ? { path: pathOf(action), files } : null;
}

/** The files last posted to this address, if any. */
export function attachmentsFor(action: string): Record<string, File[]> {
    return last && last.path === pathOf(action) ? last.files : {};
}

import { DndContext, DragOverlay, type Announcements, type UniqueIdentifier } from '@dnd-kit/core';
import { collectFields, ROOT, type DesignState } from '@/lib/forms/design';
import type { Person } from '@/types/forms';
import PhoneCanvas, { elementName, groupName } from './PhoneCanvas';
import SettingsPanel from './SettingsPanel';
import type { FormDesign } from './useFormDesign';
import WidgetPalette, { paletteLabel } from './WidgetPalette';

interface DesignStepProps {
    builder: FormDesign;
    formName: string;
    people: Person[];
    /** Fields and groups the last check flagged. */
    invalid: string[];
    error: string | null;
}

const SCREEN_READER_INSTRUCTIONS = {
    draggable:
        'To move it, press Space or Enter, then use the arrow keys. Press Space or Enter again to drop it, or Escape to cancel.',
};

/** Drag ids ("el:…", "grp:…", "zone:…", "new:…") as the person reads them. */
function dragName(design: DesignState, key: UniqueIdentifier | undefined): string {
    const text = String(key ?? '');
    const at = text.indexOf(':');
    const kind = text.slice(0, at);
    const id = text.slice(at + 1);

    if (kind === 'el') return design.elements[id] ? elementName(design.elements[id]) : 'the field';
    if (kind === 'grp') return groupName(design.sections[id]?.label);
    if (kind === 'new') return `a new “${paletteLabel(id)}”`;

    return 'the field';
}

/** Where a drop over this id lands, as the person reads it. */
function dropPlace(design: DesignState, key: UniqueIdentifier): string {
    const text = String(key);
    if (text.startsWith('zone:')) {
        const container = text.slice(5);
        return container === ROOT
            ? 'the end of the form'
            : `the end of ${groupName(design.sections[container]?.label)}`;
    }

    return `where ${dragName(design, key)} is`;
}

const capitalise = (text: string) => text.charAt(0).toUpperCase() + text.slice(1);

/** What a screen reader hears while a field or group moves, by name rather than by id. */
function announcementsFor(design: DesignState): Announcements {
    return {
        onDragStart: ({ active }) => `Picked up ${dragName(design, active.id)}.`,
        onDragOver: ({ active, over }) =>
            !over
                ? `${capitalise(dragName(design, active.id))} is not over a place it can go.`
                : over.id === active.id
                  ? `${capitalise(dragName(design, active.id))} is in its own place.`
                  : `${capitalise(dragName(design, active.id))} moves to ${dropPlace(design, over.id)}.`,
        onDragEnd: ({ active, over }) =>
            over && over.id !== active.id
                ? `Dropped ${dragName(design, active.id)} at ${dropPlace(design, over.id)}.`
                : `Dropped ${dragName(design, active.id)}. It stays where it was.`,
        onDragCancel: ({ active }) =>
            `Moving cancelled. ${capitalise(dragName(design, active.id))} stays where it was.`,
    };
}

/** Step 2, Fields: the field list, the phone preview and the selected field's settings. */
export default function DesignStep({ builder, formName, people, invalid, error }: DesignStepProps) {
    const { design, selected, dnd } = builder;
    const fields = collectFields(design);

    const subject =
        selected?.kind === 'group'
            ? design.sections[selected.id]
                ? { kind: 'group' as const, section: design.sections[selected.id] }
                : null
            : selected && design.elements[selected.id]
              ? { kind: 'element' as const, element: design.elements[selected.id] }
              : null;

    const draggingPalette = dnd.dragging?.startsWith('new:') ? dnd.dragging.slice(4) : null;

    return (
        <>
            {error && (
                <div className="rd-notice rd-notice--critical" role="alert">
                    <i className="mdi mdi-alert-circle-outline" aria-hidden="true" />
                    {error}
                </div>
            )}
            <section className="builder" aria-label="Fields">
                <DndContext
                    sensors={dnd.sensors}
                    collisionDetection={dnd.collisionDetection}
                    onDragStart={dnd.onDragStart}
                    onDragOver={dnd.onDragOver}
                    onDragEnd={dnd.onDragEnd}
                    onDragCancel={dnd.onDragCancel}
                    accessibility={{
                        announcements: announcementsFor(design),
                        screenReaderInstructions: SCREEN_READER_INSTRUCTIONS,
                    }}
                >
                    <WidgetPalette onAdd={builder.add} />

                    <div className="builder__stage">
                        <p className="builder__caption">
                            <i className="mdi mdi-cellphone" aria-hidden="true" />
                            How it looks on a phone. Click a field to change it, or drag it to move it.
                        </p>
                        <PhoneCanvas
                            design={design}
                            formName={formName}
                            selected={selected}
                            invalid={invalid}
                            onSelect={builder.select}
                            onDuplicate={builder.duplicate}
                            onRemove={builder.remove}
                        />
                    </div>

                    <div className="builder__settings">
                        <SettingsPanel
                            key={selected ? `${selected.kind}:${selected.id}` : 'none'}
                            subject={subject}
                            sources={fields.filter((field) => field.id !== selected?.id)}
                            people={people}
                            onElementChange={(patch) => selected && builder.updateElement(selected.id, patch)}
                            onSectionChange={(patch) => selected && builder.updateSection(selected.id, patch)}
                        />
                    </div>

                    <DragOverlay dropAnimation={null}>
                        {draggingPalette && (
                            <div className="palette-item palette-item--overlay">{paletteLabel(draggingPalette)}</div>
                        )}
                    </DragOverlay>
                </DndContext>
            </section>
        </>
    );
}

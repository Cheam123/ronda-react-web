<?php

namespace App\Services;

use App\Models\FormSubmission;
use App\Models\FormSubmissionDocumentUpload;
use Illuminate\Http\File;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Attachments for `file` form fields.
 *
 * Follows IFE and Task exactly: files ride along with the
 * submission as multipart, land on the DEFAULT disk under a per-parent folder
 * ("form/{id}", mirroring "ife/{id}"), and take one row each in an owned
 * table. URLs are built the same way too - see FormSubmissionDocumentUpload.
 *
 * The ordering matches IFE as well: the parent row is saved first, because the
 * folder is named after its id. The one thing forms need that IFE does not is
 * validation of a mandatory `file` field, which runs before the submission
 * exists - trustedFileAnswers() answers with the posted files' names for that
 * check, and applyToSnapshot() writes the real values once the files are down.
 */
class FormUploadService
{
    /** Largest attachment accepted, in kilobytes. */
    public const MAX_KB = 10240;

    /** Request key carrying attachments: files[el_photo][] */
    public const REQUEST_KEY = 'files';

    /** Folder root on the default disk, mirroring "ife/{id}". */
    public const ROOT = 'form';

    /**
     * Attachments posted alongside a submission, keyed by element id.
     *
     * Both shapes accepted, so a single file need not be wrapped:
     *   files[el_photo][] = <file>, <file>
     *   files[el_photo]   = <file>
     *
     * @return array<string, array<int, UploadedFile>>
     */
    public function bundledFiles(Request $request): array
    {
        $bundle = $request->file(self::REQUEST_KEY);

        if (!is_array($bundle)) {
            return [];
        }

        $byElement = [];

        foreach ($bundle as $elementId => $files) {
            foreach (is_array($files) ? $files : [$files] as $file) {
                if ($file instanceof UploadedFile && $file->isValid()) {
                    $byElement[(string) $elementId][] = $file;
                }
            }
        }

        return $byElement;
    }

    /**
     * Make every Attachment answer trustworthy before it is checked or saved.
     *
     * An attachment answer is shown on the record page as a file to open, so
     * it may only ever be one of two things:
     *  - files posted with this request (answered for now with their names,
     *    which storeFor() / applyToSnapshot() replace once they are written);
     *  - the attachments this entry already holds for that field, sent back
     *    as they were (matched on the stored value, or on the upload ids).
     * Anything else — a made-up attachment pointing somewhere else, or the web
     * page's "__files_attached__" marker with no file behind it — counts as no
     * answer, so a required field says it is required.
     *
     * Files posted under an id that is not an Attachment field are dropped.
     *
     * @param  array  $formData   the answers as sent: [{id, value}, ...] or {el_id: value}
     * @param  array<string, array<int, UploadedFile>> $byElement  bundledFiles()
     * @param  array  $schema     the form's normalized schema
     * @param  FormSubmission|null $submission  the entry being edited or filled in, if any
     * @return array{0: array<string, mixed>, 1: array<string, array<int, UploadedFile>>}
     *               [answers by element id, the files worth keeping]
     */
    public function trustedFileAnswers(array $formData, array $byElement, array $schema, ?FormSubmission $submission = null): array
    {
        $answers = $this->keyAnswers($formData);

        $fileIds = collect($schema['elements'] ?? [])
            ->filter(fn ($e) => ($e['kind'] ?? 'field') === 'field' && ($e['type'] ?? '') === 'file')
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $byElement = array_intersect_key($byElement, array_flip($fileIds));
        $stored    = $submission
            ? app(FormSchemaService::class)->answersById($submission->form_elements, $schema)
            : [];

        foreach ($fileIds as $id) {
            if (isset($byElement[$id])) {
                $answers[$id] = array_map(fn ($file) => $file->getClientOriginalName(), $byElement[$id]);
            } elseif (array_key_exists($id, $answers)) {
                $answers[$id] = $this->savedAttachments($answers[$id], $stored[$id] ?? null, $submission, $id);
            }
        }

        return [$answers, $byElement];
    }

    /**
     * The attachments an entry already holds, when that is what was sent back;
     * null for anything else.
     */
    private function savedAttachments($sent, $stored, ?FormSubmission $submission, string $elementId): ?array
    {
        if ($sent === null || $sent === '' || $sent === []) {
            return null;
        }

        // Sent back exactly as stored (this also keeps older answer shapes).
        if ($stored !== null && json_encode($sent) === json_encode($stored)) {
            return is_array($stored) ? $stored : [$stored];
        }

        if (!$submission || !is_array($sent)) {
            return null;
        }

        $items = array_is_list($sent) ? $sent : [$sent];
        $ids   = [];
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['id']) || !is_numeric($item['id'])) {
                return null;
            }
            $ids[] = (int) $item['id'];
        }

        $rows = FormSubmissionDocumentUpload::where('form_submission_id', $submission->id)
            ->where('element_id', $elementId)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        if ($rows->count() !== count(array_unique($ids))) {
            return null;
        }

        return array_map(fn ($id) => $rows[$id]->toAnswerValue(), array_values(array_unique($ids)));
    }

    /**
     * Write the files and record a row for each, exactly as IFE does.
     *
     * Rows for an element are cleared first: re-answering a field replaces its
     * attachments, the same as re-answering any other field.
     *
     * @param  array<string, array<int, UploadedFile>> $byElement
     * @return array<string, array> element id => answer value
     */
    public function storeFor(FormSubmission $submission, array $byElement, ?int $userId = null): array
    {
        $answers = [];

        foreach ($byElement as $elementId => $files) {
            FormSubmissionDocumentUpload::where('form_submission_id', $submission->id)
                ->where('element_id', $elementId)
                ->delete();

            $value = [];

            foreach (array_values($files) as $i => $file) {
                $originalName  = $file->getClientOriginalName();
                $sanitizedName = str_replace(' ', '_', pathinfo($originalName, PATHINFO_FILENAME));
                $extension     = $file->getClientOriginalExtension();

                $filename = $sanitizedName . '_' . $submission->id . '-' . ($i + 1) . '-' . time() . '.' . $extension;
                $path     = self::ROOT . '/' . $submission->id;

                Storage::putFileAs($path, new File($file), $filename);

                $row = FormSubmissionDocumentUpload::create([
                    'form_submission_id' => $submission->id,
                    'element_id'         => $elementId,
                    'path'               => $path,
                    'filename'           => $filename,
                    'original_name'      => $originalName,
                    'mime_type'          => $file->getMimeType(),
                    'size'               => $file->getSize(),
                    'upload_by'          => $userId,
                ]);

                $value[] = $row->toAnswerValue();
            }

            $answers[$elementId] = $value;
        }

        return $answers;
    }

    /**
     * Write the real file answers into the stored snapshot, replacing the
     * placeholders validation ran against.
     *
     * @param array<string, array> $answers element id => answer value
     */
    public function applyToSnapshot(FormSubmission $submission, array $answers): void
    {
        if (empty($answers)) {
            return;
        }

        $snapshot = collect($submission->form_elements ?? [])
            ->map(function ($row) use ($answers) {
                $id = is_array($row) ? ($row['id'] ?? null) : null;

                if ($id !== null && array_key_exists($id, $answers)) {
                    $row['value'] = $answers[$id];
                }

                return $row;
            })
            ->values()
            ->all();

        $submission->update(['form_elements' => $snapshot]);
    }

    /**
     * Which elements the saved answers actually kept.
     *
     * A field hidden by `visible_when`, or owned by a later stage, has its
     * answer nulled during sanitising; storing attachments for it would leave
     * rows pointing at a field that renders nothing.
     *
     * @param  array<string, array<int, UploadedFile>> $byElement
     * @return array<string, array<int, UploadedFile>>
     */
    public function keptBySnapshot(array $byElement, array $snapshot): array
    {
        $values = collect($snapshot)
            ->filter(fn ($row) => is_array($row) && isset($row['id']))
            ->keyBy('id');

        return collect($byElement)
            ->filter(function ($files, $elementId) use ($values) {
                $value = $values->get($elementId)['value'] ?? null;

                return $value !== null && $value !== [] && $value !== '';
            })
            ->all();
    }

    /**
     * Normalise `form_data` to element id => value.
     *
     * It arrives either as [{id, value}, ...] or {el_id: value, ...}.
     *
     * @return array<string, mixed>
     */
    public function keyAnswers(array $formData): array
    {
        $keyed = [];

        foreach ($formData as $key => $entry) {
            if (is_array($entry) && array_key_exists('id', $entry)) {
                $keyed[$entry['id']] = $entry['value'] ?? null;
            } else {
                $keyed[$key] = $entry;
            }
        }

        return $keyed;
    }

    /**
     * Merge extra answers in before sanitising.
     *
     * Returns the [{id, value}, ...] LIST shape, because that is what
     * FormSchemaService::answersById() reads - it calls array_values() and
     * skips anything that is not an array carrying an `id`, so handing it a
     * keyed map silently discards every answer.
     *
     * @return array<int, array{id:string, value:mixed}>
     */
    public function mergeIntoFormData(array $formData, array $extra): array
    {
        $merged = array_merge($this->keyAnswers($formData), $extra);

        return collect($merged)
            ->map(fn ($value, $id) => ['id' => (string) $id, 'value' => $value])
            ->values()
            ->all();
    }
}

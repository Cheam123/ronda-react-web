<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Claude's reading of an outlet's sales opportunities, from its type, main
 * customers, the owner's goals, halal and the places around it: a summary,
 * what characterises it, the opportunities and the ingredient needs, all
 * possibilities rather than facts. Written when those details or the area
 * change, never when a rep opens the outlet. Its opportunity and need lines
 * are turned into vectors and compared with each product's knowledge.
 *
 * Claude never sees the catalogue here, so it never picks products.
 *
 * @property array{summary: ?string, characteristics: string[], opportunities: string[], needs: string[]} $profile
 */
class OutletOpportunity extends Model
{
    protected $fillable = [
        'lead_id', 'input_hash', 'model', 'profile', 'embeddings', 'embedding_model', 'generated_at', 'error',
    ];

    protected $casts = [
        'profile'      => 'array',
        'embeddings'   => 'array',
        'generated_at' => 'datetime',
    ];

    public function lead()
    {
        return $this->belongsTo(Leads::class, 'lead_id')->withTrashed();
    }

    /** A fingerprint of what Claude reads about the outlet; orders are left out, so a purchase never rewrites it. */
    public static function inputHash(Leads $lead): string
    {
        $sorted = function (?array $list) {
            $list = array_values(array_map('strval', $list ?? []));
            sort($list);

            return $list;
        };

        return sha1(json_encode([
            $lead->business_category !== null ? (int) $lead->business_category : null,
            $sorted($lead->main_customers),
            $sorted($lead->improvement_goals),
            (bool) $lead->is_halal,
            optional($lead->area_profiled_at)->toIso8601String(),
        ]));
    }

    /** The lines compared with products: the opportunities, then the needs. */
    public function lines(): array
    {
        $profile = $this->profile ?? [];

        return array_values(array_filter(array_merge($profile['opportunities'] ?? [], $profile['needs'] ?? []), fn ($line) => trim((string) $line) !== ''));
    }

    /**
     * Each line with its vector, for the match part. Empty until the lines
     * have been embedded with the model in use.
     *
     * @return array<int, array{line: string, vector: float[]}>
     */
    public function vectors(string $model): array
    {
        if ($this->embedding_model !== $model || !is_array($this->embeddings)) {
            return [];
        }

        $out = [];
        foreach ($this->lines() as $index => $line) {
            if (isset($this->embeddings[$index]) && is_array($this->embeddings[$index])) {
                $out[] = ['line' => $line, 'vector' => array_map('floatval', $this->embeddings[$index])];
            }
        }

        return $out;
    }

    /** What reps see: the profile without the vectors. Null before Claude has written one. */
    public function present(): ?array
    {
        $profile = $this->profile ?? [];
        if (($profile['summary'] ?? null) === null && ($profile['opportunities'] ?? []) === []) {
            return null;
        }

        return [
            'summary'         => $profile['summary'] ?? null,
            'characteristics' => array_values($profile['characteristics'] ?? []),
            'opportunities'   => array_values($profile['opportunities'] ?? []),
            'needs'           => array_values($profile['needs'] ?? []),
            'written_at'      => optional($this->generated_at)->toIso8601String(),
            'date_label'      => optional($this->generated_at)->format('j M Y'),
        ];
    }
}

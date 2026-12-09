<?php

namespace App\Services\Recommendation\Knowledge;

use Symfony\Component\Process\Process;

/**
 * Turns text into vectors with a free embedding model that runs on this
 * server (scripts/embeddings/embed.py: fastembed + BAAI/bge-small-en-v1.5,
 * 384 numbers per text). Only queue jobs and `suggestions:prepare` call it;
 * a rep opening suggestions only compares vectors already saved.
 *
 * Off until EMBEDDINGS_PYTHON names a Python with fastembed installed; the
 * suggestions then rank without the match part.
 */
class Embedder
{
    public function isConfigured(): bool
    {
        return trim((string) config('ife.recommendation.embeddings.python')) !== '';
    }

    public function model(): string
    {
        return (string) config('ife.recommendation.embeddings.model', 'BAAI/bge-small-en-v1.5');
    }

    /**
     * @param array<string|int, array{type: 'query'|'passage', text: string}> $texts keyed by any id
     * @return array<string|int, float[]> the same keys, each with its vector
     * @throws \RuntimeException when the script can't run or answers wrongly
     */
    public function embed(array $texts): array
    {
        if ($texts === []) {
            return [];
        }
        if (!$this->isConfigured()) {
            throw new \RuntimeException('Embeddings are not set up (EMBEDDINGS_PYTHON).');
        }

        $input = [];
        foreach ($texts as $id => $text) {
            $input[] = ['id' => (string) $id, 'type' => $text['type'] === 'query' ? 'query' : 'passage', 'text' => (string) $text['text']];
        }

        $process = new Process(
            [(string) config('ife.recommendation.embeddings.python'), base_path('scripts/embeddings/embed.py'), '--model', $this->model(), '--cache', storage_path('app/fastembed')],
            base_path(),
            null,
            json_encode($input),
            (float) config('ife.recommendation.embeddings.timeout', 300),
        );
        $process->run();

        if (!$process->isSuccessful()) {
            throw new \RuntimeException('The embedding script failed: ' . mb_substr(trim($process->getErrorOutput()), -400));
        }

        $vectors = [];
        foreach ((array) json_decode($process->getOutput(), true) as $row) {
            if (isset($row['id'], $row['vector']) && is_array($row['vector']) && $row['vector'] !== []) {
                $vectors[(string) $row['id']] = array_map('floatval', $row['vector']);
            }
        }

        $out = [];
        foreach (array_keys($texts) as $id) {
            if (!isset($vectors[(string) $id])) {
                throw new \RuntimeException('The embedding script returned no vector for ' . $id . '.');
            }
            $out[$id] = $vectors[(string) $id];
        }

        return $out;
    }

    /** How close two vectors point, -1 to 1 (1 the same meaning). 0 when either is empty or they differ in size. */
    public static function cosine(array $a, array $b): float
    {
        if ($a === [] || count($a) !== count($b)) {
            return 0.0;
        }

        $dot = $na = $nb = 0.0;
        foreach ($a as $i => $x) {
            $y   = $b[$i];
            $dot += $x * $y;
            $na  += $x * $x;
            $nb  += $y * $y;
        }

        return $na > 0 && $nb > 0 ? $dot / (sqrt($na) * sqrt($nb)) : 0.0;
    }
}

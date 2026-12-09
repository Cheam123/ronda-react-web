<?php

namespace App\Console\Commands;

use App\Services\Recommendation\Knowledge\SuggestionPreparation;
use Illuminate\Console\Command;

/**
 * Gets the catalogue and outlets ready for product suggestions: Claude writes
 * any product knowledge or outlet opportunity profile that is missing or out
 * of date, and the embedding model turns them into vectors. Saving a product
 * or an outlet does the same for that one in the background; this catches up
 * on everything at once (after setting up the key or the model, or with
 * --fresh to have Claude write all of it again).
 *
 *     php artisan suggestions:prepare
 *     php artisan suggestions:prepare --products --fresh
 *     php artisan suggestions:prepare --lead=12 --lead=40
 */
class PrepareSuggestions extends Command
{
    protected $signature = 'suggestions:prepare
        {--products : Only the product catalogue}
        {--outlets : Only outlets}
        {--lead=* : Only these outlets (ids)}
        {--fresh : Have Claude write everything again, even what is up to date}';

    protected $description = 'Write product knowledge and outlet opportunity profiles with Claude, and embed them';

    public function handle(SuggestionPreparation $preparation): int
    {
        $leads    = array_values(array_filter(array_map('intval', (array) $this->option('lead'))));
        $products = $this->option('products') || (!$this->option('outlets') && $leads === []);
        $outlets  = $this->option('outlets') || $leads !== [] || !$this->option('products');
        $fresh    = (bool) $this->option('fresh');

        if (!$preparation->claudeReady()) {
            $this->warn('Claude is not set up (ANTHROPIC_API_KEY): products keep the knowledge they have, and outlets get no opportunity profile.');
        }
        if (!$preparation->embeddingsReady()) {
            $this->warn('Embeddings are not set up (EMBEDDINGS_PYTHON): nothing gets vectors, so suggestions rank without the match part.');
        }

        $failed = 0;
        if ($products) {
            $this->line('Products…');
            $result = $preparation->products(null, $fresh);
            $this->info(sprintf('Products: knowledge written for %d, vectors for %d.', $result['written'], $result['embedded']));
            $failed += $this->failures($result['failed'], 'Product');
        }
        if ($outlets) {
            $this->line('Outlets…');
            $result = $preparation->outlets($leads === [] ? null : $leads, $fresh);
            $this->info(sprintf('Outlets: opportunity profiles written for %d, vectors for %d.', $result['written'], $result['embedded']));
            $failed += $this->failures($result['failed'], 'Outlet');
        }

        $usage = $preparation->usage;
        if ($usage['calls'] > 0) {
            $this->info(sprintf('Claude: %d calls, %s input and %s output tokens.', $usage['calls'], number_format($usage['input_tokens']), number_format($usage['output_tokens'])));
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @param array<int, string> $failed */
    private function failures(array $failed, string $what): int
    {
        foreach (array_slice($failed, 0, 10, true) as $id => $error) {
            $this->error("{$what} {$id}: {$error}");
        }
        if (count($failed) > 10) {
            $this->error(sprintf('…and %d more.', count($failed) - 10));
        }

        return count($failed);
    }
}

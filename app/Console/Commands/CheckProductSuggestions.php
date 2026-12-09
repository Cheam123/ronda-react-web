<?php

namespace App\Console\Commands;

use App\Services\Recommendation\ProductCheck;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Checks how well product suggestions find what outlets order, against the
 * most popular products and random picks: see ProductCheck for the method.
 * The result is also saved for Admin > Product suggestions.
 *
 *     php artisan products:check
 */
class CheckProductSuggestions extends Command
{
    protected $signature = 'products:check {--no-save : Print only; keep the last saved result}';

    protected $description = 'Check product suggestions against popular and random picks on held-back orders';

    /**
     * Where the newest result is kept, for the admin page: one file per
     * database, so a check of the test database never shows on the demo's.
     */
    public static function resultPath(): string
    {
        $database = preg_replace('/[^A-Za-z0-9_-]/', '', (string) config('database.connections.' . config('database.default') . '.database')) ?: 'app';

        return (string) (config('ife.recommendation.products.check_path') ?: storage_path("app/reports/products-check-{$database}.json"));
    }

    /** The newest saved result, or null before the first check. */
    public static function lastResult(): ?array
    {
        $path = self::resultPath();

        return is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    }

    public static function save(array $result): void
    {
        File::ensureDirectoryExists(dirname(self::resultPath()));
        File::put(self::resultPath(), json_encode($result, JSON_PRETTY_PRINT));
    }

    public function handle(ProductCheck $check): int
    {
        $result = $check->run();
        $pct    = fn (?float $value) => $value === null ? '—' : round($value * 100, 1) . '%';
        $k      = $result['k'];

        $this->info("Settings version {$result['version']}. Outlets checked: {$result['outlets']} (each has at least " . ProductCheck::MIN_PRODUCTS . ' ordered products; a quarter are hidden).');
        $this->table(
            ['Picks', "Precision@{$k}", "Recall@{$k}"],
            [
                ['Product suggestions', $pct($result['engine']['precision']), $pct($result['engine']['recall'])],
                ['  without the match part', $pct($result['no_match']['precision'] ?? null), $pct($result['no_match']['recall'] ?? null)],
                ['Most popular', $pct($result['popularity']['precision']), $pct($result['popularity']['recall'])],
                ['Random', $pct($result['random']['precision']), $pct($result['random']['recall'])],
            ]
        );
        $this->info("The match part (Claude's reading of the outlet against each product) changes the top {$k} at {$pct($result['match']['changed'] ?? null)} of the {$result['match']['outlets']} outlets with an opportunity profile.");
        $this->info("The area around the outlet changes the top {$k} at {$pct($result['area']['changed'])} of the {$result['area']['outlets']} outlets with an area profile.");
        $this->info("Different products in the top lists: {$result['variety']['products']} of {$result['variety']['active']} active.");
        $this->table(['Most suggested', 'Outlets', 'Share'], array_map(fn ($row) => [$row['name'], $row['outlets'], $pct($row['share'])], $result['variety']['top']));
        $this->warn('The demo orders were made by a generator: this shows how closely the rules agree with it, not how well they sell.');

        if (!$this->option('no-save')) {
            self::save($result);
            $this->line('Saved for Admin > Product suggestions.');
        }

        return self::SUCCESS;
    }
}

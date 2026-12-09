<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A version of the settings product suggestions are worked out with
 * (weights, minimum score and coverage, list length), so every saved
 * suggestion says what it was worked out with and the report can tell
 * versions apart. Nobody edits them in the app: the settings live in config
 * (ife.recommendation.products), and the first time they differ from the
 * newest version a new version is recorded by itself.
 */
class SuggestionVersion extends Model
{
    /** The parts of a product's fit, as people name them. */
    public const PARTS = [
        'match'     => "Fits Claude's reading of the outlet",
        'type'      => 'Outlet type suits',
        'customers' => 'Main customers',
        'area'      => 'Area around the outlet',
    ];

    protected $fillable = ['settings', 'note', 'created_by'];

    protected $casts = [
        'settings' => 'array',
    ];

    private static ?self $current = null;

    /** The version in use: the newest, or a new one when config has changed since. */
    public static function current(): self
    {
        if (self::$current !== null && self::$current->exists && self::query()->max('id') === self::$current->id) {
            return self::$current;
        }

        $defaults = self::defaults();
        $latest   = self::query()->latest('id')->first();
        if ($latest === null || !self::same($latest->settings ?? [], $defaults)) {
            $latest = DB::transaction(function () use ($defaults) {
                $newest = self::query()->lockForUpdate()->latest('id')->first();

                return $newest !== null && self::same($newest->settings ?? [], $defaults)
                    ? $newest
                    : self::create(['settings' => $defaults, 'note' => $newest === null ? 'The starting settings' : 'The settings in config changed']);
            });
        }

        return self::$current = $latest;
    }

    /** Forgets the version kept for this request (between tests, or after config changes). */
    public static function forget(): void
    {
        self::$current = null;
    }

    /** The settings in config. */
    public static function defaults(): array
    {
        $config = (array) config('ife.recommendation.products', []);

        return [
            'weights'      => array_map('floatval', $config['weights'] ?? []),
            'min_score'    => (float) ($config['min_score'] ?? 0),
            'min_coverage' => (float) ($config['min_coverage'] ?? 0),
            'limit'        => (int) ($config['limit'] ?? 5),
            'window_days'  => (int) ($config['window_days'] ?? 30),
            'flags'        => $config['flags'] ?? ['min_pitches' => 5, 'reason_share' => 0.4],
        ];
    }

    /** One setting, falling back to config for anything an older version didn't store. */
    public function setting(string $key): mixed
    {
        return $this->settings[$key] ?? self::defaults()[$key] ?? null;
    }

    /** "Version 3" */
    public function number(): int
    {
        return (int) self::query()->where('id', '<=', $this->id)->count();
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function suggestions()
    {
        return $this->hasMany(ProductSuggestion::class);
    }

    /** The same weights, minimum score and coverage, and list length (numbers compared as numbers). */
    private static function same(array $saved, array $config): bool
    {
        $weights = fn (array $list) => collect($list)->map(fn ($weight) => round((float) $weight, 4))->sortKeys()->all();

        return $weights($saved['weights'] ?? []) === $weights($config['weights'])
            && round((float) ($saved['min_score'] ?? -1), 4) === round($config['min_score'], 4)
            && round((float) ($saved['min_coverage'] ?? -1), 4) === round($config['min_coverage'], 4)
            && (int) ($saved['limit'] ?? -1) === $config['limit'];
    }
}

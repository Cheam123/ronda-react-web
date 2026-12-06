<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A version of the settings product suggestions are worked out with. The
 * newest is the one in use. An admin adds one from Admin > Products >
 * Suggestion settings, with a note saying why; version 1 is the app's
 * config (ife.recommendation.products), added the first time it is needed.
 * Every suggestion records its version, so versions can be compared on
 * what reps and outlets did with them.
 */
class SuggestionVersion extends Model
{
    /** The parts of a product's fit, as the settings page names them. */
    public const PARTS = [
        'type'      => 'Outlet type suits',
        'goes_with' => 'Goes with what they order',
        'customers' => 'Main customers',
        'price'     => 'Price level',
        'needs'     => 'What the owner needs',
        'area'      => 'Area around the outlet',
    ];

    protected $fillable = ['settings', 'note', 'created_by'];

    protected $casts = [
        'settings' => 'array',
    ];

    private static ?self $current = null;

    /** The version in use: the newest, or version 1 from config when there is none yet. */
    public static function current(): self
    {
        if (self::$current !== null && self::$current->exists && self::query()->max('id') === self::$current->id) {
            return self::$current;
        }

        $latest = self::query()->latest('id')->first();
        if ($latest === null) {
            $latest = DB::transaction(fn () => self::query()->lockForUpdate()->latest('id')->first()
                ?? self::create(['settings' => self::defaults(), 'note' => 'The starting settings']));
        }

        return self::$current = $latest;
    }

    /** Forgets the version kept for this request (after a save, and between tests). */
    public static function forget(): void
    {
        self::$current = null;
    }

    /** The settings in config: version 1. */
    public static function defaults(): array
    {
        $config = (array) config('ife.recommendation.products', []);

        return [
            'weights'     => $config['weights'] ?? [],
            'min_score'   => (float) ($config['min_score'] ?? 0.5),
            'limit'       => (int) ($config['limit'] ?? 5),
            'window_days' => (int) ($config['window_days'] ?? 30),
            'flags'       => $config['flags'] ?? ['min_pitches' => 5, 'reason_share' => 0.4],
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
}

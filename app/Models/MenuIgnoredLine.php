<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A menu line an admin marked "Not a drink", left out of the unrecognised list. */
class MenuIgnoredLine extends Model
{
    protected $fillable = ['name', 'text', 'user_id'];

    /** The key a line is compared by: "Kaya Toast" and "KAYA TOAST" are one line. */
    public static function keyFor(string $text): string
    {
        return mb_strtolower(trim($text));
    }
}

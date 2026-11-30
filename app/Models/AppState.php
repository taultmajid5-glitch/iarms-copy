<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppState extends Model
{
    protected $table = 'app_states';
    protected $primaryKey = 'key';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'key',
        'value',
    ];

    protected $casts = [
        'value' => 'array',
    ];

    /**
     * Helper to get state by key with default
     */
    public static function getVal(string $key, $default = null)
    {
        $item = static::find($key);
        return $item ? $item->value : $default;
    }

    /**
     * Helper to set state by key
     */
    public static function setVal(string $key, $value)
    {
        return static::updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );
    }
}

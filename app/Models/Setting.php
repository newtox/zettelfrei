<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

#[Fillable(['key', 'value'])]
class Setting extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * Reads a site setting. All settings are cached together until one changes.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $all = Cache::rememberForever('settings', fn () => static::query()->pluck('value', 'key')->all());

        return $all[$key] ?? $default;
    }

    /**
     * Saves a site setting and clears the cache.
     */
    public static function put(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget('settings');
    }

    /**
     * The theme of the start page, or the default theme if the saved one doesn't exist.
     */
    public static function siteTheme(): string
    {
        $theme = static::get('site_theme');

        return array_key_exists((string) $theme, Room::THEMES) ? $theme : config('zettelfrei.default_theme');
    }
}

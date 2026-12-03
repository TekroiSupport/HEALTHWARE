<?php

namespace App\Services;

use App\Domain\Admin\SettingsCatalog;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Business settings Admin changed on the Settings tab (docs/SPEC.md section 23.8). They override
 * config('crm.<key>') for every request, so the code that reads config needs no change. Each
 * change is audited. The queue worker picks a change up when it restarts.
 */
final class Settings
{
    private const CACHE = 'crm.app_settings';

    public function __construct(private readonly Audit $audit) {}

    /** Apply the saved values over the defaults. Quiet when the table is not there yet. */
    public static function apply(): void
    {
        try {
            $saved = Cache::rememberForever(self::CACHE, fn () => DB::table('app_settings')->pluck('value', 'key')
                ->map(fn ($v) => json_decode($v, true))->all());
        } catch (Throwable) {
            return; // before the first migration
        }
        self::$defaults = [];
        foreach (array_keys(SettingsCatalog::all()) as $key) {
            self::$defaults[$key] = config("crm.{$key}");
        }
        foreach ($saved as $key => $value) {
            if (array_key_exists($key, SettingsCatalog::all())) {
                config(["crm.{$key}" => $value]);
            }
        }
    }

    /** The value before Admin's change: config/crm.php (the server's .env, or the spec's default). */
    public static function defaultFor(string $key): mixed
    {
        return array_key_exists($key, self::$defaults) ? self::$defaults[$key] : config("crm.{$key}");
    }

    /** @var array<string, mixed> */
    private static array $defaults = [];

    public function set(User $by, string $key, ?string $raw): void
    {
        [$value, $problem] = SettingsCatalog::parse($key, $raw);
        if ($problem !== null) {
            throw ValidationException::withMessages(['value' => $problem]);
        }
        $old = config("crm.{$key}");
        DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value), 'updated_by' => $by->id, 'updated_at' => now(), 'created_at' => now()]);
        Cache::forget(self::CACHE);
        config(["crm.{$key}" => $value]);
        $this->audit->record($by, 'changed', 'Setting', SettingsCatalog::all()[$key]['label'], ['value' => $old], ['value' => $value]);
    }

    /** Back to the default in config/crm.php (the server's .env, or the spec's). */
    public function reset(User $by, string $key): void
    {
        $default = self::defaultFor($key);
        $old = config("crm.{$key}");
        DB::table('app_settings')->where('key', $key)->delete();
        Cache::forget(self::CACHE);
        config(["crm.{$key}" => $default]);
        $this->audit->record($by, 'reset to default', 'Setting', SettingsCatalog::all()[$key]['label'], ['value' => $old], ['value' => $default]);
    }
}

<?php

namespace App\Modules\Governance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

class SystemSetting extends Model
{
    private const CACHE_KEY = 'epms_system_settings_map';

    /** @var array<string, array{value: ?string, value_type: string}>|null */
    private static ?array $memoryCache = null;

    protected $table = 'system_settings';

    protected $fillable = [
        'group',
        'key',
        'value',
        'value_type',
        'description',
        'updated_by',
    ];

    protected static function booted(): void
    {
        $flush = static function (): void {
            self::$memoryCache = null;
            Cache::forget(self::CACHE_KEY);
        };

        static::saved($flush);
        static::deleted($flush);
    }

    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public static function clearCache(): void
    {
        self::$memoryCache = null;
        Cache::forget(self::CACHE_KEY);
    }

    public static function getValue(string $key, mixed $default = null): mixed
    {
        if (self::$memoryCache === null || app()->runningUnitTests()) {
            $map = Cache::remember(self::CACHE_KEY, 300, static function (): array {
                $rows = [];
                foreach (static::query()->get(['key', 'value', 'value_type']) as $row) {
                    $rows[$row->key] = [
                        'value' => $row->value,
                        'value_type' => $row->value_type,
                    ];
                }

                return $rows;
            });

            if (! app()->runningUnitTests()) {
                self::$memoryCache = $map;
            }
        } else {
            $map = self::$memoryCache;
        }

        if (! array_key_exists($key, $map)) {
            return $default;
        }

        $entry = $map[$key];

        return match ($entry['value_type']) {
            'integer' => (int) $entry['value'],
            'boolean' => filter_var($entry['value'], FILTER_VALIDATE_BOOLEAN),
            'json' => json_decode((string) $entry['value'], true),
            default => $entry['value'],
        };
    }

    /**
     * Reversible feature flag controlling SMV-based individual scoring vs Line-based Non-SMV scoring.
     * Defaults to false (Line-based Non-SMV active) when unset.
     */
    public static function isSmvEnabled(): bool
    {
        return (bool) static::getValue('enable_smv_module', false);
    }

    public static function setBoolean(
        string $key,
        bool $value,
        string $group = 'assessment',
        string $description = '',
    ): void {
        static::query()->updateOrCreate(
            ['key' => $key],
            [
                'group' => $group,
                'value' => $value ? 'true' : 'false',
                'value_type' => 'boolean',
                'description' => $description !== '' ? $description : $key,
            ]
        );

        static::clearCache();
    }
}

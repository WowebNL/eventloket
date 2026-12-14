<?php

declare(strict_types=1);

namespace App\Models;

use App\Listeners\RecordZgwApiVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The last API version one ZGW API reported for one ZGW connection, written by
 * {@see RecordZgwApiVersion} from the API-version response header.
 *
 * @property string $connection
 * @property string $api
 * @property string $version
 * @property Carbon $observed_at
 */
class ZgwApiVersion extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'connection',
        'api',
        'version',
        'observed_at',
    ];

    protected function casts(): array
    {
        return [
            'observed_at' => 'datetime',
        ];
    }

    /**
     * The observed versions of one API, keyed by connection name.
     *
     * @return array<string, self>
     */
    public static function forApi(string $api): array
    {
        return self::query()
            ->where('api', $api)
            ->get()
            ->keyBy('connection')
            ->all();
    }
}

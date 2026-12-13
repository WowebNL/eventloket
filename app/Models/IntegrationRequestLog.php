<?php

declare(strict_types=1);

namespace App\Models;

use App\Listeners\LogIntegrationRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One metadata row per outgoing HTTP call to an integration outside ZGW, written
 * by {@see LogIntegrationRequest}. Bodies and query strings are never stored;
 * for an integration with a secret in its URL path the path is not stored either.
 *
 * @property string $integration
 * @property string $method
 * @property string $host
 * @property string|null $path
 * @property int|null $status_code
 * @property bool $failed
 * @property bool $connection_failed
 * @property int|null $duration_ms
 * @property int|null $user_id
 * @property int|null $municipality_id
 */
class IntegrationRequestLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'integration',
        'method',
        'host',
        'path',
        'status_code',
        'failed',
        'connection_failed',
        'duration_ms',
        'user_id',
        'municipality_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'failed' => 'boolean',
            'connection_failed' => 'boolean',
            'duration_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Municipality, $this> */
    public function municipality(): BelongsTo
    {
        return $this->belongsTo(Municipality::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

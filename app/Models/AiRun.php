<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One run of the daily discovery (scheduled at 1 AM IST, or started by staff),
 * or of the monthly OpenStreetMap extract import (trigger "import").
 */
class AiRun extends Model
{
    use HasUlids;

    /** Requested from the admin; picked up by the scheduler within a minute. */
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    /** Staff pressed Stop; the run ends after the current category. */
    public const STOPPING = 'stopping';

    public const STOPPED = 'stopped';

    public const COMPLETED = 'completed';

    /** Finished, but OpenStreetMap was down or descriptions had to be skipped. */
    public const DEGRADED = 'degraded';

    public const FAILED = 'failed';

    /** Statuses of a run that has ended. */
    public const ENDED = [self::COMPLETED, self::DEGRADED, self::FAILED, self::STOPPED];

    protected $fillable = ['trigger', 'status', 'category_slug', 'stats', 'found_count', 'described_count', 'published_count', 'ai_tokens', 'error', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return [
            'stats' => 'array',
            'found_count' => 'integer',
            'described_count' => 'integer',
            'published_count' => 'integer',
            'alerted_at' => 'datetime',
            'ai_tokens' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'requested_by');
    }

    public function discoveries(): HasMany
    {
        return $this->hasMany(AiDiscovery::class, 'run_id');
    }
}

<?php

namespace App\Models;

use App\Enums\EventStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string $location
 * @property string|null $image_path
 * @property Carbon $start_at
 * @property Carbon $end_at
 * @property Carbon $sale_start_at
 * @property Carbon $sale_end_at
 * @property EventStatus $status
 * @property int $created_by
 */
class Event extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'description',
        'location',
        'image_path',
        'start_at',
        'end_at',
        'sale_start_at',
        'sale_end_at',
    ];

    protected function casts(): array
    {
        return [
            'start_at' => 'datetime',
            'end_at' => 'datetime',
            'sale_start_at' => 'datetime',
            'sale_end_at' => 'datetime',
            'status' => EventStatus::class,
        ];
    }

    public function scopePubliclyAvailable(Builder $query, ?Carbon $now = null): Builder
    {
        $now ??= now()->utc();

        return $query
            ->where('status', EventStatus::PUBLISHED->value)
            ->where('end_at', '>', $now);
    }

    public function isPubliclyAvailable(?Carbon $now = null): bool
    {
        $now ??= now()->utc();

        return $this->status === EventStatus::PUBLISHED && $this->end_at->gt($now);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function ticketTypes(): HasMany
    {
        return $this->hasMany(TicketType::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }
}

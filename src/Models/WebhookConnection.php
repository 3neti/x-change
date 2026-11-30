<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LBHurtado\XChange\Enums\WebhookConnectionAuthType;
use LBHurtado\XChange\Enums\WebhookConnectionStatus;

class WebhookConnection extends Model
{
    protected $table = 'x_change_webhook_connections';

    protected $fillable = [
        'owner_type',
        'owner_id',
        'key',
        'name',
        'base_url',
        'status',
        'auth_type',
        'secret',
        'supported_events',
        'supported_methods',
        'default_headers',
        'configuration_version',
        'rotated_at',
        'metadata',
        'created_by_type',
        'created_by_id',
    ];

    protected $hidden = [
        'secret',
        'default_headers',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'status' => WebhookConnectionStatus::class,
            'auth_type' => WebhookConnectionAuthType::class,
            'secret' => 'encrypted',
            'supported_events' => 'array',
            'supported_methods' => 'array',
            'default_headers' => 'array',
            'configuration_version' => 'integer',
            'rotated_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function scopeForOwner(Builder $query, Model $owner): Builder
    {
        return $query
            ->where('owner_type', $owner->getMorphClass())
            ->where('owner_id', (string) $owner->getKey());
    }

    public function isUsable(): bool
    {
        return $this->status === WebhookConnectionStatus::Active;
    }

    public function supports(string $event, string $method): bool
    {
        return in_array($event, $this->supported_events ?? [], true)
            && in_array($method, $this->supported_methods ?? [], true);
    }
}

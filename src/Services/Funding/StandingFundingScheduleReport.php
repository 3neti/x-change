<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Funding;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

final class StandingFundingScheduleReport
{
    public int $due = 0;

    public int $admitted = 0;

    public int $queued = 0;

    private ?string $oldestDueAt = null;

    private array $skips = [];

    private array $samples = [];

    public function __construct(private string $provider, private string $trigger) {}

    public function observeDue(Builder $query, int $intervalSeconds): void
    {
        $this->due = (clone $query)->count();
        $unchecked = (clone $query)->whereNull('last_checked_at')
            ->orderByRaw('COALESCE(activated_at, created_at)')->first(['activated_at', 'created_at']);
        $checked = (clone $query)->whereNotNull('last_checked_at')
            ->oldest('last_checked_at')->first(['last_checked_at']);
        $firstDue = $unchecked?->activated_at ?? $unchecked?->created_at;
        $nextDue = $checked?->last_checked_at?->addSeconds($intervalSeconds);
        $this->oldestDueAt = ($firstDue !== null && ($nextDue === null || $firstDue->lt($nextDue))
            ? $firstDue
            : $nextDue)?->toIso8601String();
    }

    public function skip(string $reason, int $count = 1, ?int $addressId = null): void
    {
        if ($count > 0) {
            $this->skips[$reason] = ($this->skips[$reason] ?? 0) + $count;
        }

        if ($addressId !== null && count($this->samples) < 10) {
            $this->samples[] = ['address_id' => $addressId, 'reason' => $reason];
        }
    }

    public function record(): void
    {
        Log::info('standing_funding.scheduler_tick', [
            'provider' => $this->provider,
            'trigger' => $this->trigger,
            'due' => $this->due,
            'admitted' => $this->admitted,
            'queue_acknowledged' => $this->queued,
            'oldest_due_at' => $this->oldestDueAt,
            'skips' => $this->skips,
            'samples' => $this->samples,
        ]);
    }
}

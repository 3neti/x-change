<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Jobs\Reserve;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use LBHurtado\XChange\Services\Commercial\AutomaticRevenueSweep;

final class ProcessRevenueSweepRequest implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $uniqueFor = 300;

    public function __construct(public readonly int $requestId)
    {
        $this->onQueue(config('x-change.reserve_transfer.queue', 'x-change-issuance'));
    }

    public function uniqueId(): string
    {
        return 'revenue-sweep:'.$this->requestId;
    }

    /** @return list<string> */
    public function tags(): array
    {
        return ['package:x-change', 'lane:issuance', 'job:ProcessRevenueSweepRequest'];
    }

    public function handle(AutomaticRevenueSweep $sweeps): void
    {
        $sweeps->process($this->requestId);
    }
}

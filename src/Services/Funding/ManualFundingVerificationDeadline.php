<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Funding;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Psr\Http\Message\RequestInterface;

final class ManualFundingVerificationDeadline
{
    private ?int $deadline = null;

    public function run(Closure $check): mixed
    {
        $this->deadline = hrtime(true) + 8_000_000_000;

        try {
            return $check();
        } finally {
            $this->deadline = null;
        }
    }

    public function limit(callable $next, RequestInterface $request, array $options): mixed
    {
        if ($this->deadline !== null) {
            $remaining = ($this->deadline - hrtime(true)) / 1_000_000_000;

            if ($remaining <= 0) {
                throw new ConnectionException('The manual funding verification deadline elapsed.');
            }

            foreach (['timeout', 'connect_timeout'] as $option) {
                $configured = (float) ($options[$option] ?? 0);
                $options[$option] = $configured > 0 ? min($configured, $remaining) : $remaining;
            }
        }

        return $next($request, $options);
    }
}

<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LBHurtado\XChange\Services\Treasury\ApplyProductionTreasuryCutover;
use LBHurtado\XChange\Services\Treasury\TreasuryProductionCutoverReview;

function productionCutoverReviewFixture(): array
{
    $account = fn (string $account, string $role, int $bank, int $inventory, array $rows): array => [
        'account' => $account, 'role' => $role, 'target_available' => true, 'bank_status' => 'observed',
        'ledger_matches_inventory' => true, 'target_total_minor' => $bank, 'bank_available_minor' => $bank,
        'bank_observed_at' => '2026-12-28T04:31:44+00:00', 'inventory_reference' => 'inventory:'.$role,
        'treasury_inventory_minor' => $inventory, 'resource' => 'resource:'.$role,
        'positions' => $rows,
    ];
    $position = fn (string $reference, string $purpose, string $role, int $opening, int $closing): array => [
        'position' => $reference, 'purpose' => $purpose, 'resource' => 'resource:'.$role,
        'amount_minor' => $opening, 'target_minor' => $closing,
    ];

    return [
        'bank_reads_verified' => true,
        'gqcc' => ['replayed' => true, 'reference' => 'gqcc-existing-release'],
        'accounts' => [
            $account('113-001-00001-9', 'shared', 9000, 11000, [
                $position('lester', 'client_funds', 'shared', 7000, 9000),
                $position('reserve', 'pay_code_reserve', 'shared', 4000, 0),
            ]),
            $account('113-001-00006-8', 'dedicated', 1500, 1000, [
                $position('francesca', 'client_funds', 'dedicated', 1000, 1500),
            ]),
        ],
    ];
}

it('shows individual production closures and any unsupported reductions without applying', function (): void {
    $review = app(TreasuryProductionCutoverReview::class)->build(productionCutoverReviewFixture(), [[
        'position' => 'reserve', 'kind' => 'held_return',
        'records' => [['reference' => 'return:1', 'amount_minor' => 2300]],
    ]]);

    expect($review['apply'])->toBe('blocked_pending_production_writer_and_review')
        ->and($review['gqcc']['additional_credit_minor'])->toBe(0)
        ->and($review['accounts']['113-001-00001-9']['inventory_delta_minor'])->toBe(-2000)
        ->and($review['accounts']['113-001-00006-8']['inventory_delta_minor'])->toBe(500)
        ->and($review['obligations'][0]['closure'])->toContain('never submitted')
        ->and($review['unmatched_reductions_minor'])->toBe(['reserve' => 1700]);
});

it('blocks over-attribution and mismatched bank evidence in a production review', function (): void {
    $service = app(TreasuryProductionCutoverReview::class);
    $fixture = productionCutoverReviewFixture();
    expect(fn () => $service->build($fixture, [[
        'position' => 'reserve', 'kind' => 'held_return',
        'records' => [['reference' => 'return:1', 'amount_minor' => 4001]],
    ]]))->toThrow(DomainException::class, 'exceed their position reduction');

    $fixture['accounts'][0]['bank_available_minor']++;
    expect(fn () => $service->build($fixture, []))->toThrow(DomainException::class, 'checkpoints');
});

it('fences a concurrent Treasury writer on PostgreSQL before applying a cutover', function (): void {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Requires the isolated PostgreSQL fixture.');
    }

    $fence = new ReflectionMethod(ApplyProductionTreasuryCutover::class, 'fence');
    $service = app(ApplyProductionTreasuryCutover::class);
    config()->set('database.connections.cutover_contender', config('database.connections.testing'));
    $contender = DB::connection('cutover_contender');
    $contender->beginTransaction();
    try {
        $contender->statement('LOCK TABLE treasury_positions IN ROW EXCLUSIVE MODE');
        expect(fn () => DB::transaction(fn () => $fence->invoke($service)))
            ->toThrow(QueryException::class, 'could not obtain lock');
    } finally {
        $contender->rollBack();
    }

    DB::transaction(function () use ($fence, $service): void {
        $fence->invoke($service);
        $lock = DB::selectOne(
            "SELECT count(*) AS count FROM pg_locks WHERE pid = pg_backend_pid() AND mode = 'ShareRowExclusiveLock' AND relation = 'treasury_positions'::regclass AND granted"
        );
        expect((int) $lock->count)->toBe(1);
    });
});

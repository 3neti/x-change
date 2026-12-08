<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Banking;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use LBHurtado\XChange\Actions\Banking\CommissionAssignedPayableQr;
use LBHurtado\XChange\Models\BankAccountAssignment;
use Throwable;

final class CommissionAssignedPayableQrCommand extends Command
{
    protected $signature = 'xchange:banking:commission-payable-qr {assignment} {--actor=} {--monitoring-confirmed}';

    protected $description = 'Commission a dedicated account for payable QR collection';

    public function handle(CommissionAssignedPayableQr $action): int
    {
        $model = config('auth.providers.users.model');
        $actor = is_string($model) && is_subclass_of($model, Model::class)
            ? $model::query()->find($this->option('actor')) : null;
        $assignment = BankAccountAssignment::query()->find($this->argument('assignment'));
        if (! $actor instanceof Model || ! $assignment instanceof BankAccountAssignment) {
            $this->components->error('The actor or account assignment was not found.');

            return self::FAILURE;
        }
        try {
            $action->handle($assignment, $actor, (bool) $this->option('monitoring-confirmed'));
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error('The account could not be commissioned. Check the authorized operator and account readiness.');

            return self::FAILURE;
        }
        $this->components->info('Dedicated payable QR commissioned.');

        return self::SUCCESS;
    }
}

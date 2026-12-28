<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Console\Commands\Treasury;

use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use LBHurtado\XChange\Services\Treasury\TreasuryFreshStartApply;
use LBHurtado\XChange\Services\Treasury\TreasuryProductionCutoverReview;
use Symfony\Component\Yaml\Yaml;
use Throwable;

final class ReviewTreasuryProductionCutoverCommand extends Command
{
    protected $signature = 'x-change:treasury:baseline:review-production
        {manifest : Opening balance YAML manifest}
        {obligations : YAML containing the independently matched obligation records}
        {--return= : Frozen GQCC return reference}
        {--evidence= : Original GQCC retirement evidence reference}
        {--fee-no-submission-evidence= : Original GQCC fee evidence reference}';

    protected $description = 'Review the exact production opening entries and individual obligations without posting';

    public function handle(TreasuryFreshStartApply $apply, TreasuryProductionCutoverReview $review): int
    {
        try {
            $manifest = $this->readLocalYaml((string) $this->argument('manifest'));
            $obligations = $this->readLocalYaml((string) $this->argument('obligations'));
            $validator = Validator::make(['obligations' => $obligations], [
                'obligations' => 'present|array|list',
                'obligations.*' => 'required|array:position,kind,records',
                'obligations.*.position' => 'required|string|max:191',
                'obligations.*.kind' => 'required|string|max:50',
                'obligations.*.records' => 'required|array|list',
                'obligations.*.records.*' => 'required|array:reference,amount_minor',
                'obligations.*.records.*.reference' => 'required|string|max:191|distinct:strict',
                'obligations.*.records.*.amount_minor' => 'required|integer:strict|min:1',
            ]);

            if ($validator->fails()) {
                throw new DomainException('Invalid obligation references, amounts, or structure.');
            }
            $preview = $apply->run(
                $manifest,
                (string) $this->option('return'),
                (string) $this->option('evidence'),
                false,
                $this->option('fee-no-submission-evidence'),
            );
            $result = $review->build($preview, $obligations);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        } catch (DomainException $exception) {
            $this->components->error($exception->getMessage());
        } catch (Throwable) {
            $this->components->error('The production cutover review could not be prepared.');
        }

        return self::FAILURE;
    }

    private function readLocalYaml(string $path): mixed
    {
        if (str_contains($path, '://') || ! is_file($path) || ! is_readable($path)) {
            throw new DomainException('Provide a readable local YAML file.');
        }

        return Yaml::parseFile($path);
    }
}

<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Contracts;

interface TreasuryFreshStartFixtureWriter
{
    public function post(array $accounts, array $postings, string $audit, string $evidence): void;
}

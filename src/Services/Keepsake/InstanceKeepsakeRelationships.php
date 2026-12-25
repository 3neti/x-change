<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Keepsake;

use LBHurtado\XChange\Exceptions\InstanceKeepsakeException;

final class InstanceKeepsakeRelationships
{
    public function __construct(private readonly InstanceKeepsakeSchemaValidator $schemas) {}

    /** @param array<string,mixed> $manifest
     * @param  callable(string): (string|false)  $read
     */
    public function validateEntries(array $manifest, callable $read): void
    {
        $documents = $entries = [];
        $seen = ['manifest.json' => true, 'manifest.sha256' => true];
        foreach ($manifest['entries'] as $entry) {
            $path = $entry['path'];
            $this->check(is_string($path) && ! isset($seen[strtolower($path)]) && preg_match('~^[a-zA-Z0-9_-][a-zA-Z0-9_.-]*(/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*)*$~D', $path) === 1);
            $seen[strtolower($path)] = true;
            $entries[$path] = $entry;
            $bytes = $read($path);
            $this->check(is_string($bytes) && strlen($bytes) === $entry['size'] && hash('sha256', $bytes) === $entry['sha256']);
            if (str_starts_with($path, 'snapshot/') && str_ends_with($path, '.json')) {
                $key = basename($path, '.json');
                $this->check($entry['mime_type'] === 'application/json' && ($key === 'location' ? str_starts_with($path, 'snapshot/evidence/') : $path === "snapshot/$key.json"));
                $this->schemas->validate($path, $bytes);
                $document = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
                $this->check($document['schema'] === "x-change.instance-keepsake.$key.v1");
                if ($key !== 'location') {
                    $documents[$key] = $document;
                }
            } elseif (str_starts_with($path, 'snapshot/')) {
                $this->check(preg_match('~^snapshot/(stamps|splashes|evidence)/~', $path) === 1 && (@getimagesizefromstring($bytes)['mime'] ?? null) === $entry['mime_type']);
            }
        }
        $this->check(is_int($manifest['omission_count']) && $manifest['complete'] === ($manifest['omission_count'] === 0));
        $this->validate($documents, $entries, $manifest['omission_count']);
    }

    /** @param array<string,array<string,mixed>> $documents
     * @param  array<string,array{path:string,mime_type:string,size:int,sha256:string}>  $entries
     */
    public function validate(array $documents, array $entries, int $omissions): void
    {
        $accounts = $this->index($documents['accounts']['accounts'] ?? [], 'account_reference', 'account');
        $codes = $this->index($documents['pay-codes']['pay_codes'] ?? [], 'reference', 'pay-code');
        foreach ($codes as $code) {
            $this->check(! isset($documents['accounts']) || isset($accounts[$code['account_reference']]));
        }
        $claims = $this->index($documents['redemptions']['records'] ?? [], 'reference', 'claim');
        $contacts = $this->index($documents['redeemer-contacts']['records'] ?? [], 'reference', 'redeemer');
        $this->check(! isset($documents['redeemer-contacts']) || isset($documents['redemptions']));
        $this->check(! array_intersect(['redemptions', 'stamp-artifacts', 'rider-content'], array_keys($documents)) || isset($documents['pay-codes']));
        $used = $claimNumbers = [];
        foreach ($claims as $claim) {
            $this->check(isset($codes[$claim['voucher']]));
            $this->check(! isset($claimNumbers[$claim['voucher']][$claim['claim_number']]));
            $claimNumbers[$claim['voucher']][$claim['claim_number']] = true;
            if ($claim['redeemer'] !== null) {
                $this->check(isset($contacts[$claim['redeemer']]));
                $used[$claim['redeemer']] = true;
            }
        }
        $this->check(count($contacts) === count($used) && count(array_unique(array_column($contacts, 'mobile'))) === count($contacts));
        $unlinked = array_filter($entries, static fn (array $entry): bool => (bool) preg_match('~^snapshot/(evidence|stamps|splashes)/~', $entry['path']));
        $reported = $this->validateEvidence($documents, $codes, $claims, $unlinked);
        $reported += $this->validateArtwork($documents, $codes, $unlinked);
        $this->check($reported === $omissions);
        $this->check(! $unlinked);
    }

    private function validateEvidence(array $documents, array $codes, array $claims, array &$unlinked): int
    {
        $owners = [];
        foreach ($documents['claim-evidence']['records'] ?? [] as $row) {
            $path = $row['archive_path'];
            $this->check(is_string($path) && isset($unlinked[$path]) && preg_match('~^snapshot/evidence/(pay-code-[0-9]{6})/(claim-[0-9]{6}|legacy)/(selfie|signature|location)\.(jpg|png|webp)$~D', $path, $parts) === 1);
            [, $voucher,$claim,$requirement,$extension] = $parts;
            $this->check(! isset($documents['pay-codes']) || isset($codes[$voucher]));
            $this->check($row['requirement'] === $requirement && $row['source'] === ($claim === 'legacy' ? 'legacy' : 'durable'));
            if ($claim !== 'legacy') {
                $this->check(! isset($documents['redemptions']) || ($claims[$claim]['voucher'] ?? null) === $voucher);
                $owners[$claim] ??= $voucher;
                $this->check($owners[$claim] === $voucher);
            }
            $this->check($row['mime_type'] === 'image/'.($extension === 'jpg' ? 'jpeg' : $extension));
            foreach (['sha256', 'size', 'mime_type'] as $field) {
                $this->check($row[$field] === $unlinked[$path][$field]);
            }
            unset($unlinked[$path]);
            if ($requirement === 'location') {
                unset($unlinked[dirname($path).'/location.json']);
            }
        }
        $missing = $documents['claim-evidence']['omissions'] ?? [];
        foreach ($missing as $omission) {
            $this->check(is_string($omission['reason']) && $omission['reason'] !== '' && is_string($omission['reference']) && preg_match('/^(pay-code-[0-9]{6}):(selfie|signature|location)$/D', $omission['reference'], $match) === 1);
            $this->check(! isset($documents['pay-codes']) || isset($codes[$match[1]]));
        }

        return count($missing);
    }

    private function validateArtwork(array $documents, array $codes, array &$unlinked): int
    {
        $omissions = 0;
        $riders = [];
        foreach (['rider-content', 'stamp-artifacts'] as $scope) {
            if (! isset($documents[$scope])) {
                continue;
            }
            $rows = $this->index($documents[$scope]['records'], 'voucher', 'pay-code');
            $this->check(count($rows) === count($codes));
            $missing = $this->index($documents[$scope]['omissions'], 'reference', 'pay-code');
            $omissions += count($missing);
            foreach ($rows as $ref => $row) {
                $this->check(isset($codes[$ref]));
                $stamp = $scope === 'stamp-artifacts';
                $hash = $row[$stamp ? 'sha256' : 'splash_sha256'];
                if (! $stamp) {
                    $riders[$ref] = $row;
                } elseif (isset($riders[$ref])) {
                    $this->check(($riders[$ref]['stamp']['sha256'] ?? null) === $hash);
                }
                $path = $row['archive_path'];
                if (isset($missing[$ref])) {
                    $this->check($missing[$ref]['reason'] === $scope.'_unavailable' && $hash !== null && $path === null);
                    unset($missing[$ref]);

                    continue;
                }
                if ($hash === null) {
                    $this->check($path === null);

                    continue;
                }
                $this->check(is_string($path) && isset($unlinked[$path]) && $unlinked[$path]['sha256'] === $hash);
                $extension = pathinfo($path, PATHINFO_EXTENSION);
                $this->check(in_array($extension, $stamp ? ['png'] : ['png', 'jpeg', 'gif', 'webp'], true) && $unlinked[$path]['mime_type'] === 'image/'.$extension);
                $this->check($path === 'snapshot/'.($stamp ? 'stamps' : 'splashes').'/'.$ref.'.'.$extension);
                unset($unlinked[$path]);
            }
            $this->check(! $missing);
        }

        return $omissions;
    }

    /** @param list<array<string,mixed>> $rows
     * @return array<string,array<string,mixed>>
     */
    private function index(array $rows, string $key, string $prefix): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $ref = $row[$key] ?? null;
            $this->check(is_string($ref) && preg_match('/^'.$prefix.'-[0-9]{6}$/D', $ref) === 1 && ! isset($indexed[$ref]));
            $indexed[$ref] = $row;
        }

        return $indexed;
    }

    private function check(bool $valid): void
    {
        if (! $valid) {
            throw new InstanceKeepsakeException('integrity_mismatch', 'Inconsistent keepsake references, artifacts or omissions.');
        }
    }
}

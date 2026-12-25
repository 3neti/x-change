<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Keepsake\Contributors;

use LBHurtado\XChange\Contracts\Keepsake\InstanceKeepsakeContributor;
use LBHurtado\XChange\Contracts\RiderStampArtifactStoreContract;
use LBHurtado\XChange\Data\Keepsake\InstanceKeepsakeContext;
use LBHurtado\XChange\Data\Keepsake\InstanceKeepsakeContribution;
use LBHurtado\XChange\Exceptions\InstanceKeepsakeException;
use LBHurtado\XChange\Services\Keepsake\CanonicalKeepsakeJson;

final readonly class StampArtifactKeepsakeContributor implements InstanceKeepsakeContributor
{
    public function key(): string
    {
        return 'stamp-artifacts';
    }

    public function snapshotSchemaVersion(): int
    {
        return 1;
    }

    public function blueprintSchemaVersion(): ?int
    {
        return null;
    }

    public function __construct(private CanonicalKeepsakeJson $json, private RiderStampArtifactStoreContract $stamps) {}

    public function contribute(InstanceKeepsakeContext $context): InstanceKeepsakeContribution
    {
        $rows = $artifacts = $omissions = [];
        $summary = ['verified' => 0, 'unavailable' => 0, 'no_descriptor' => 0];
        foreach ($context->vouchers as $item) {
            $voucher = $item['model'];
            $reference = $item['reference'];
            $stamp = $this->stamps->descriptor($voucher);
            $row = ['voucher' => $reference, 'archive_path' => null];
            $bytes = null;
            $row['sha256'] = $expected = $stamp?->sha256;
            $mime = 'image/png';
            $extension = 'png';
            if ($stamp) {
                $bytes = $this->stamps->read($voucher)?->contents;
            }
            if (! $expected) {
                $summary['no_descriptor']++;
            } elseif (! is_string($bytes) || ! hash_equals($expected, hash('sha256', $bytes)) || ! $extension) {
                if (! $context->allowIncomplete) {
                    throw new InstanceKeepsakeException('artifact_unavailable', 'Stored '.$this->key().' artwork unavailable for '.$reference.'.');
                }
                $summary['unavailable']++;
                $omissions[] = ['reference' => $reference, 'reason' => $this->key().'_unavailable'];
            } else {
                $summary['verified']++;
                $row['archive_path'] = 'snapshot/stamps/'.$reference.'.'.$extension;
                $artifacts[] = ['path' => $row['archive_path'], 'source' => $this->key(), 'size' => strlen($bytes), 'mime_type' => $mime, 'sha256' => $expected, ...($context->materializeArtifacts ? ['contents' => $bytes] : [])];
            }
            $rows[] = $row;
        }

        return new InstanceKeepsakeContribution($this->key(), 1, null, snapshotFiles: ['snapshot/'.$this->key().'.json' => $this->json->encode(['schema' => 'x-change.instance-keepsake.'.$this->key().'.v1', 'records' => $rows, 'omissions' => $omissions])], artifacts: $artifacts, summary: $summary, omissions: $omissions);
    }
}

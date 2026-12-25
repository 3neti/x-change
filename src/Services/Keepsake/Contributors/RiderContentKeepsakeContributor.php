<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Keepsake\Contributors;

use LBHurtado\XChange\Contracts\Keepsake\InstanceKeepsakeContributor;
use LBHurtado\XChange\Contracts\RiderSplashArtworkSnapshotterContract;
use LBHurtado\XChange\Contracts\RiderStampArtifactStoreContract;
use LBHurtado\XChange\Data\Keepsake\InstanceKeepsakeContext;
use LBHurtado\XChange\Data\Keepsake\InstanceKeepsakeContribution;
use LBHurtado\XChange\Exceptions\InstanceKeepsakeException;
use LBHurtado\XChange\Services\Keepsake\CanonicalKeepsakeJson;

final readonly class RiderContentKeepsakeContributor implements InstanceKeepsakeContributor
{
    public function key(): string
    {
        return 'rider-content';
    }

    public function snapshotSchemaVersion(): int
    {
        return 1;
    }

    public function blueprintSchemaVersion(): ?int
    {
        return null;
    }

    public function __construct(private CanonicalKeepsakeJson $json, private RiderStampArtifactStoreContract $stamps, private RiderSplashArtworkSnapshotterContract $splashes) {}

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
            $rider = data_get($voucher->metadata, 'instructions.rider', []);
            foreach (['message', 'message_format', 'url', 'redirect_url', 'splash', 'splash_format', 'splash_timeout'] as $key) {
                $value = data_get($rider, $key);
                $row[$key] = is_scalar($value) ? $value : null;
                $summary[$key] = ($summary[$key] ?? 0) + (int) filled($row[$key]);
            }
            $row['design_id'] = data_get($rider, 'stamp.design_id') ?? data_get($voucher->metadata, 'instructions.metadata.custom.rider_stamp_design.id');
            $row['design_version'] = data_get($rider, 'stamp.design_version') ?? data_get($voucher->metadata, 'instructions.metadata.custom.rider_stamp_design.version');
            $row['stamp_settings'] = [];
            foreach (['theme', 'source', 'version', 'fit', 'scrim', 'position', 'show_logo', 'show_tagline', 'claim_marker', 'copy_source', 'artwork_source', 'artwork_treatment', 'claim_marker_position'] as $setting) {
                $value = data_get($rider, 'stamp.'.$setting);
                if (is_scalar($value)) {
                    $row['stamp_settings'][$setting] = $value;
                }
            }
            $row['stamp'] = $stamp?->toArray();
            $summary['stamp_descriptors'] = ($summary['stamp_descriptors'] ?? 0) + (int) ($stamp !== null);
            $expected = $row['splash_sha256'] = data_get($voucher->metadata, 'instructions.metadata.custom.rider_splash_artwork.sha256');
            $extension = null;
            if ($expected) {
                $url = $this->splashes->dataUrl($voucher);
                if ($url && preg_match('~^data:(image/(?:png|jpeg|webp|gif));base64,~', $url, $match)) {
                    $bytes = base64_decode(substr($url, strlen($match[0])), true);
                    $mime = $match[1];
                    $extension = substr($mime, 6);
                    if (! is_string($bytes) || (@getimagesizefromstring($bytes)['mime'] ?? null) !== $mime) {
                        $extension = null;
                    }
                }
            }
            if (! $expected) {
                $summary['no_descriptor']++;
            } elseif (! is_string($expected) || ! is_string($bytes) || ! hash_equals($expected, hash('sha256', $bytes)) || ! $extension) {
                if (! $context->allowIncomplete) {
                    throw new InstanceKeepsakeException('artifact_unavailable', 'Stored '.$this->key().' artwork unavailable for '.$reference.'.');
                }
                $summary['unavailable']++;
                $omissions[] = ['reference' => $reference, 'reason' => $this->key().'_unavailable'];
            } else {
                $summary['verified']++;
                $row['archive_path'] = 'snapshot/splashes/'.$reference.'.'.$extension;
                $artifacts[] = ['path' => $row['archive_path'], 'source' => $this->key(), 'size' => strlen($bytes), 'mime_type' => $mime, 'sha256' => $expected, ...($context->materializeArtifacts ? ['contents' => $bytes] : [])];
            }
            $rows[] = $row;
        }

        return new InstanceKeepsakeContribution($this->key(), 1, null, snapshotFiles: ['snapshot/'.$this->key().'.json' => $this->json->encode(['schema' => 'x-change.instance-keepsake.'.$this->key().'.v1', 'records' => $rows, 'omissions' => $omissions])], artifacts: $artifacts, summary: $summary, omissions: $omissions);
    }
}

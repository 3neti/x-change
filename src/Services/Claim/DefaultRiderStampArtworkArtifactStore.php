<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Claim;

use Illuminate\Support\Facades\Storage;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Contracts\RiderStampArtworkArtifactStoreContract;
use LBHurtado\XChange\Data\Claim\ClaimShareCardData;
use LBHurtado\XChange\Data\Claim\RiderStampArtworkArtifactData;
use Throwable;

final readonly class DefaultRiderStampArtworkArtifactStore implements RiderStampArtworkArtifactStoreContract
{
    public function __construct(
        private RiderStampArtworkRenderer $renderer,
    ) {}

    public function materialize(Voucher $voucher, bool $force = false): ?RiderStampArtworkArtifactData
    {
        $existing = $this->descriptor($voucher);

        if (! $force && $existing instanceof RiderStampArtworkArtifactData && $this->read($voucher) !== null) {
            return $existing;
        }

        try {
            $contents = $this->renderer->render($voucher);
        } catch (Throwable) {
            return null;
        }

        if (! is_string($contents) || $contents === '') {
            return null;
        }

        $artifact = $this->artifactFromContents($contents);
        if (! $artifact instanceof RiderStampArtworkArtifactData) {
            return null;
        }

        try {
            $disk = Storage::disk($this->disk());
            $path = $this->path($artifact);

            if ($disk->exists($path)) {
                if (! hash_equals($artifact->sha256, hash('sha256', (string) $disk->get($path)))) {
                    return null;
                }
            } elseif (! $disk->put($path, $contents)) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        $metadata = is_array($voucher->metadata) ? $voucher->metadata : [];
        data_set(
            $metadata,
            data_get($metadata, 'instructions.execution.schema') === 'voucher.execution.v2'
                ? 'rider_stamp_artwork_artifact'
                : 'instructions.metadata.custom.rider_stamp_artwork_artifact',
            $artifact->toArray(),
        );
        $voucher->forceFill(['metadata' => $metadata])->save();
        $voucher->refresh();

        return $this->read($voucher) === null ? null : $artifact;
    }

    public function descriptor(Voucher $voucher): ?RiderStampArtworkArtifactData
    {
        return RiderStampArtworkArtifactData::fromArray(data_get($voucher, 'metadata.rider_stamp_artwork_artifact')
            ?? data_get($voucher, 'instructions.metadata.custom.rider_stamp_artwork_artifact'));
    }

    public function read(Voucher $voucher): ?ClaimShareCardData
    {
        $artifact = $this->descriptor($voucher);

        if (! $artifact instanceof RiderStampArtworkArtifactData) {
            return null;
        }

        try {
            $contents = Storage::disk($this->disk())->get($this->path($artifact));
        } catch (Throwable) {
            return null;
        }

        if (! is_string($contents) || ! hash_equals($artifact->sha256, hash('sha256', $contents))) {
            return null;
        }

        return $this->artifactFromContents($contents) === null
            ? null
            : new ClaimShareCardData(contents: $contents, etag: '"'.$artifact->sha256.'"', immutable: true);
    }

    private function artifactFromContents(string $contents): ?RiderStampArtworkArtifactData
    {
        $dimensions = @getimagesizefromstring($contents);

        if (
            $contents === ''
            || ! is_array($dimensions)
            || ($dimensions['mime'] ?? null) !== RiderStampArtworkArtifactData::MimeType
            || (int) ($dimensions[0] ?? 0) !== RiderStampArtworkArtifactData::Width
            || (int) ($dimensions[1] ?? 0) !== RiderStampArtworkArtifactData::Height
        ) {
            return null;
        }

        return new RiderStampArtworkArtifactData(
            sha256: hash('sha256', $contents),
            width: (int) $dimensions[0],
            height: (int) $dimensions[1],
            mimeType: (string) $dimensions['mime'],
            renderedAt: now()->toIso8601String(),
        );
    }

    private function path(RiderStampArtworkArtifactData $artifact): string
    {
        return trim((string) config('x-change.claim.artwork_artifact.directory', 'x-change/claim/stamp-artwork-artifacts'), '/')
            .'/'.$artifact->sha256.'.png';
    }

    private function disk(): string
    {
        return (string) config('x-change.claim.share.artifact.disk', 'local');
    }
}

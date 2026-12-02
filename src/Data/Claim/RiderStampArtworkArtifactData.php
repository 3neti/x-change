<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Data\Claim;

final readonly class RiderStampArtworkArtifactData
{
    public const string Schema = 'x-change.rider-stamp-artwork-artifact.v1';

    public const string MimeType = 'image/png';

    public const int Width = 1200;

    public const int Height = 630;

    public function __construct(
        public string $sha256,
        public int $width,
        public int $height,
        public string $mimeType,
        public string $renderedAt,
    ) {}

    /**
     * @return array{schema: string, sha256: string, width: int, height: int, mime_type: string, rendered_at: string}
     */
    public function toArray(): array
    {
        return [
            'schema' => self::Schema,
            'sha256' => $this->sha256,
            'width' => $this->width,
            'height' => $this->height,
            'mime_type' => $this->mimeType,
            'rendered_at' => $this->renderedAt,
        ];
    }

    public static function fromArray(mixed $value): ?self
    {
        if (
            ! is_array($value)
            || ($value['schema'] ?? null) !== self::Schema
            || preg_match('/^[a-f0-9]{64}$/', (string) ($value['sha256'] ?? '')) !== 1
            || ($value['width'] ?? null) !== self::Width
            || ($value['height'] ?? null) !== self::Height
            || ($value['mime_type'] ?? null) !== self::MimeType
            || ! is_string($value['rendered_at'] ?? null)
            || trim($value['rendered_at']) === ''
        ) {
            return null;
        }

        return new self(
            sha256: (string) $value['sha256'],
            width: (int) $value['width'],
            height: (int) $value['height'],
            mimeType: (string) $value['mime_type'],
            renderedAt: $value['rendered_at'],
        );
    }
}

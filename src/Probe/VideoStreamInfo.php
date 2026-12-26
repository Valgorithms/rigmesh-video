<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Probe;

/**
 * Immutable metadata for a video (or still-image) stream reported by ffprobe.
 */
final readonly class VideoStreamInfo
{
    public function __construct(
        public int $index,
        public string $codecName,
        public int $width,
        public int $height,
        public ?string $pixelFormat = null,
        public ?float $fps = null,
        public ?int $frameCount = null,
        public ?int $bitRate = null,
        public int $rotation = 0,
        public ?string $colorSpace = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'index' => $this->index,
            'codec_name' => $this->codecName,
            'width' => $this->width,
            'height' => $this->height,
            'pixel_format' => $this->pixelFormat,
            'fps' => $this->fps,
            'frame_count' => $this->frameCount,
            'bit_rate' => $this->bitRate,
            'rotation' => $this->rotation,
            'color_space' => $this->colorSpace,
        ];
    }
}

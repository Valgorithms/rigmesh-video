<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Probe;

/**
 * Immutable metadata for an audio stream reported by ffprobe.
 */
final readonly class AudioStreamInfo
{
    public function __construct(
        public int $index,
        public string $codecName,
        public ?int $sampleRate = null,
        public ?int $channels = null,
        public ?int $bitRate = null,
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
            'sample_rate' => $this->sampleRate,
            'channels' => $this->channels,
            'bit_rate' => $this->bitRate,
        ];
    }
}

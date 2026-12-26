<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Probe;

/**
 * Normalized container/stream inspection report (`rigmesh.video.media_info.v1`).
 */
final readonly class MediaInfo
{
    public const string SCHEMA = 'rigmesh.video.media_info.v1';

    /**
     * @param list<VideoStreamInfo> $videoStreams
     * @param list<AudioStreamInfo> $audioStreams
     */
    public function __construct(
        public string $formatName,
        public float $durationSeconds,
        public ?int $sizeBytes,
        public ?int $bitRate,
        public array $videoStreams,
        public array $audioStreams,
        public bool $isStillImage,
        public string $provenance = 'measured',
    ) {
    }

    public function hasAudio(): bool
    {
        return $this->audioStreams !== [];
    }

    public function primaryVideo(): ?VideoStreamInfo
    {
        return $this->videoStreams[0] ?? null;
    }

    public function primaryAudio(): ?AudioStreamInfo
    {
        return $this->audioStreams[0] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'format_name' => $this->formatName,
            'duration_seconds' => $this->durationSeconds,
            'size_bytes' => $this->sizeBytes,
            'bit_rate' => $this->bitRate,
            'has_audio' => $this->hasAudio(),
            'is_still_image' => $this->isStillImage,
            'video_streams' => array_map(static fn (VideoStreamInfo $s): array => $s->toArray(), $this->videoStreams),
            'audio_streams' => array_map(static fn (AudioStreamInfo $s): array => $s->toArray(), $this->audioStreams),
            'provenance' => $this->provenance,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Pipeline;

/**
 * Single chunk entry emitted by ChunkPlanner for distributed transcoding/analysis.
 */
final readonly class VideoChunk
{
    public function __construct(
        public int $index,
        public float $startSeconds,
        public float $durationSeconds,
        public ?string $assignedPeerId = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'index' => $this->index,
            'start_seconds' => $this->startSeconds,
            'duration_seconds' => $this->durationSeconds,
            'assigned_peer_id' => $this->assignedPeerId,
        ];
    }
}

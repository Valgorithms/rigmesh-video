<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Pipeline;

use InvalidArgumentException;
use RuntimeException;

/**
 * Deterministic fixed-duration and GOP/keyframe-aligned chunk planner (`rigmesh.video.chunk_plan.v1`)
 * for distributing heavy transcoding or analysis jobs across rigmesh peers.
 */
final class ChunkPlanner
{
    public const string SCHEMA = 'rigmesh.video.chunk_plan.v1';

    /**
     * @param list<string> $peerIds
     * @return list<VideoChunk>
     */
    public static function planFixedDuration(
        float $totalDurationSeconds,
        float $targetChunkSeconds,
        array $peerIds = [],
        int $maxChunks = 256,
    ): array {
        self::assertDurationInputs($totalDurationSeconds, $targetChunkSeconds, $maxChunks);

        $chunks = [];
        $start = 0.0;
        $index = 0;
        $peerCount = count($peerIds);

        while ($start < $totalDurationSeconds - 1e-6) {
            if ($index >= $maxChunks) {
                throw new RuntimeException("Chunk plan exceeds maximum allowed chunks ({$maxChunks}).");
            }
            $dur = min($targetChunkSeconds, $totalDurationSeconds - $start);
            $peer = $peerCount > 0 ? $peerIds[$index % $peerCount] : null;
            $chunks[] = new VideoChunk(
                index: $index,
                startSeconds: round($start, 6),
                durationSeconds: round($dur, 6),
                assignedPeerId: $peer,
            );
            $start += $dur;
            $index++;
        }

        return $chunks;
    }

    /**
     * Snap chunk boundaries to GOP keyframes >= minChunkSeconds apart.
     *
     * @param list<float> $keyframeTimestamps
     * @param list<string> $peerIds
     * @return list<VideoChunk>
     */
    public static function planAtKeyframes(
        float $totalDurationSeconds,
        array $keyframeTimestamps,
        float $minChunkSeconds,
        array $peerIds = [],
        int $maxChunks = 256,
    ): array {
        self::assertDurationInputs($totalDurationSeconds, $minChunkSeconds, $maxChunks);

        $sorted = [];
        foreach ($keyframeTimestamps as $ts) {
            if (is_finite($ts) && $ts > 0.0 && $ts < $totalDurationSeconds) {
                $sorted[] = $ts;
            }
        }
        sort($sorted, SORT_NUMERIC);

        $cuts = [0.0];
        $lastCut = 0.0;
        foreach ($sorted as $kf) {
            if (($kf - $lastCut) >= $minChunkSeconds - 1e-6) {
                $cuts[] = $kf;
                $lastCut = $kf;
            }
        }
        $cuts[] = $totalDurationSeconds;

        $chunkCount = count($cuts) - 1;
        if ($chunkCount > $maxChunks) {
            throw new RuntimeException("Keyframe chunk plan ({$chunkCount}) exceeds maximum allowed chunks ({$maxChunks}).");
        }

        $chunks = [];
        $peerCount = count($peerIds);
        for ($i = 0; $i < $chunkCount; $i++) {
            $start = $cuts[$i];
            $end = $cuts[$i + 1];
            $dur = $end - $start;
            if ($dur <= 1e-6) {
                continue;
            }
            $peer = $peerCount > 0 ? $peerIds[$i % $peerCount] : null;
            $chunks[] = new VideoChunk(
                index: count($chunks),
                startSeconds: round($start, 6),
                durationSeconds: round($dur, 6),
                assignedPeerId: $peer,
            );
        }

        return $chunks;
    }

    /**
     * Build a safe ffmpeg concat demuxer file content with single-quote escaping.
     *
     * @param list<string> $chunkPaths
     */
    public static function buildConcatListContent(array $chunkPaths): string
    {
        if ($chunkPaths === []) {
            throw new InvalidArgumentException('chunkPaths must not be empty.');
        }

        $lines = [];
        foreach ($chunkPaths as $path) {
            if ($path === '' || str_contains($path, "\0") || str_contains($path, "\r") || str_contains($path, "\n")) {
                throw new InvalidArgumentException('Concat chunk paths must not be empty or contain control newlines/NULs.');
            }
            $escaped = str_replace("'", "'\\''", str_replace('\\', '/', $path));
            $lines[] = "file '{$escaped}'";
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<VideoChunk> $chunks
     * @return array<string, mixed>
     */
    public static function toPlanArray(array $chunks, string $mode, float $totalDurationSeconds): array
    {
        return [
            'schema' => self::SCHEMA,
            'mode' => $mode,
            'total_duration_seconds' => $totalDurationSeconds,
            'chunk_count' => count($chunks),
            'chunks' => array_map(static fn (VideoChunk $c): array => $c->toArray(), $chunks),
        ];
    }

    private static function assertDurationInputs(float $totalDurationSeconds, float $chunkSeconds, int $maxChunks): void
    {
        if (!is_finite($totalDurationSeconds) || $totalDurationSeconds <= 0.0) {
            throw new InvalidArgumentException('totalDurationSeconds must be finite and positive.');
        }
        if (!is_finite($chunkSeconds) || $chunkSeconds <= 0.0) {
            throw new InvalidArgumentException('chunk duration must be finite and positive.');
        }
        if ($maxChunks < 1) {
            throw new InvalidArgumentException('maxChunks must be >= 1.');
        }
    }
}

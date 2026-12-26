<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Valgorithms\Rigmesh\Video\Pipeline\ChunkPlanner;

final class ChunkPlannerTest extends TestCase
{
    public function testPlansFixedDurationChunksWithRoundRobinPeers(): void
    {
        $chunks = ChunkPlanner::planFixedDuration(25.0, 10.0, ['peer_a', 'peer_b']);

        self::assertCount(3, $chunks);
        self::assertSame(0.0, $chunks[0]->startSeconds);
        self::assertSame(10.0, $chunks[0]->durationSeconds);
        self::assertSame('peer_a', $chunks[0]->assignedPeerId);
        self::assertSame('peer_b', $chunks[1]->assignedPeerId);
        self::assertSame(20.0, $chunks[2]->startSeconds);
        self::assertSame(5.0, $chunks[2]->durationSeconds);
        self::assertSame('peer_a', $chunks[2]->assignedPeerId);
    }

    public function testPlansKeyframeAlignedChunks(): void
    {
        $chunks = ChunkPlanner::planAtKeyframes(30.0, [0.0, 2.0, 5.5, 11.0, 14.0, 22.5, 30.0], 10.0, ['p1', 'p2']);

        self::assertCount(3, $chunks);
        self::assertSame(0.0, $chunks[0]->startSeconds);
        self::assertSame(11.0, $chunks[0]->durationSeconds);
        self::assertSame(11.0, $chunks[1]->startSeconds);
        self::assertSame(11.5, $chunks[1]->durationSeconds);
        self::assertSame(22.5, $chunks[2]->startSeconds);
        self::assertSame(7.5, $chunks[2]->durationSeconds);
    }

    public function testEnforcesMaxChunksLimit(): void
    {
        $this->expectException(RuntimeException::class);
        ChunkPlanner::planFixedDuration(100.0, 10.0, [], 5);
    }

    public function testBuildsEscapedConcatListContent(): void
    {
        $content = ChunkPlanner::buildConcatListContent(["chunks/part'1.mp4", 'chunks\\part2.mp4']);
        self::assertSame("file 'chunks/part'\\''1.mp4'\nfile 'chunks/part2.mp4'\n", $content);

        $this->expectException(InvalidArgumentException::class);
        ChunkPlanner::buildConcatListContent(["bad\npath.mp4"]);
    }
}

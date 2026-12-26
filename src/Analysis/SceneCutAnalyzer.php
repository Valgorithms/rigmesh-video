<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Analysis;

use Closure;
use Valgorithms\Rigmesh\Video\Pipeline\FfmpegPipelineBuilder;
use Valgorithms\Rigmesh\Video\Policy\VideoPolicy;
use Valgorithms\Rigmesh\Video\Process\ProcessCapture;

/**
 * Deterministic scene/shot cut detector wrapping ffmpeg's `select='gt(scene,...)',showinfo`.
 */
final class SceneCutAnalyzer implements VideoAnalyzerInterface
{
    public const string ID = 'scene_cut';

    /** @var Closure(list<string>): array{exit_code: int, stdout: string, stderr: string} */
    private readonly Closure $executor;

    /**
     * @param (callable(list<string>): array{exit_code: int, stdout: string, stderr: string})|null $executor
     */
    public function __construct(
        private readonly string $ffmpegBin = 'ffmpeg',
        ?callable $executor = null,
    ) {
        $this->executor = $executor !== null
            ? ($executor instanceof Closure ? $executor : Closure::fromCallable($executor))
            : static fn (array $argv): array => ProcessCapture::run($argv);
    }

    public function id(): string
    {
        return self::ID;
    }

    public function isForensic(): bool
    {
        return false;
    }

    public function supportsStillImages(): bool
    {
        return false;
    }

    public function analyze(string $inputPath, array $options, VideoPolicy $policy): AnalysisResult
    {
        $threshold = isset($options['threshold']) ? (float) $options['threshold'] : 0.35;
        $cmd = FfmpegPipelineBuilder::buildSceneDetectCommand($this->ffmpegBin, $inputPath, $threshold);
        $res = ($this->executor)($cmd);

        if (($res['exit_code'] ?? 1) !== 0) {
            return new AnalysisResult(
                analyzerId: self::ID,
                kind: 'scene_cuts',
                passed: false,
                metrics: ['threshold' => $threshold, 'cut_count' => 0],
                warnings: [trim((string) ($res['stderr'] ?? 'Scene detection command failed.'))],
                provenance: 'measured',
            );
        }

        $cuts = self::parseShowinfoTimestamps(($res['stderr'] ?? '') . "\n" . ($res['stdout'] ?? ''));

        return new AnalysisResult(
            analyzerId: self::ID,
            kind: 'scene_cuts',
            passed: true,
            metrics: [
                'threshold' => $threshold,
                'cut_count' => count($cuts),
            ],
            events: $cuts,
            provenance: 'measured',
        );
    }

    /**
     * Parse ffmpeg `showinfo` lines containing `n:<frame>` and `pts_time:<seconds>`.
     *
     * @return list<array{frame: int, pts_time: float}>
     */
    public static function parseShowinfoTimestamps(string $output): array
    {
        $cuts = [];
        if (preg_match_all('/\bn:\s*([0-9]+)\b[^\r\n]*?\bpts_time:\s*([0-9]+(?:\.[0-9]+)?)\b/', $output, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $m) {
                $cuts[] = [
                    'frame' => (int) $m[1],
                    'pts_time' => (float) $m[2],
                ];
            }
        }

        return $cuts;
    }
}

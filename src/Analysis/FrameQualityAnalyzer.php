<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Analysis;

use Closure;
use InvalidArgumentException;
use Valgorithms\Rigmesh\Video\Pipeline\FfmpegPipelineBuilder;
use Valgorithms\Rigmesh\Video\Policy\VideoPolicy;
use Valgorithms\Rigmesh\Video\Process\ProcessCapture;

/**
 * Deterministic video/frame quality analyzer: unique-frame FPS, duplicate-frame holds,
 * photosensitive flash rate at final playback speed, and optional reference SSIM/PSNR.
 */
final class FrameQualityAnalyzer implements VideoAnalyzerInterface
{
    public const string ID = 'frame_quality';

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
        return true;
    }

    public function analyze(string $inputPath, array $options, VideoPolicy $policy): AnalysisResult
    {
        $captureFps = isset($options['capture_fps']) ? (float) $options['capture_fps'] : 25.0;
        $slowMo = isset($options['slow_mo_factor']) ? (float) $options['slow_mo_factor'] : 1.0;
        $minUniqueFps = isset($options['min_unique_fps']) ? (float) $options['min_unique_fps'] : 22.0;
        $maxHold = isset($options['max_hold_frames']) ? (int) $options['max_hold_frames'] : 2;
        $maxFlash = isset($options['max_flashes_per_second']) ? (float) $options['max_flashes_per_second'] : 3.0;
        $threshold = isset($options['luma_delta_threshold']) ? (float) $options['luma_delta_threshold'] : 20.0;

        $probeRes = ($this->executor)(FfmpegPipelineBuilder::buildCombinedQualityProbeCommand($this->ffmpegBin, $inputPath));
        $probeStdout = (string) ($probeRes['stdout'] ?? '');
        $probeStderr = (string) ($probeRes['stderr'] ?? '');

        $frameStats = self::evaluateFrames(
            self::parseFramemd5($probeStdout),
            $captureFps,
            $slowMo,
            $minUniqueFps,
            $maxHold,
        );
        $flashStats = self::evaluateFlashRate(
            self::parseSignalstatsYavg($probeStderr . "\n" . $probeStdout),
            $captureFps / $slowMo,
            $maxFlash,
            $threshold,
        );

        $warnings = [...$frameStats['failures'], ...$flashStats['failures']];
        $metrics = [
            'total_frames' => $frameStats['total_frames'],
            'unique_frames' => $frameStats['unique_frames'],
            'effective_unique_fps' => $frameStats['effective_unique_fps'],
            'max_hold_frames' => $frameStats['max_hold_frames'],
            'peak_flashes_per_second' => $flashStats['peak_flashes_per_second'],
            'flash_violations' => $flashStats['violations'],
        ];

        if (isset($options['reference_path']) && is_string($options['reference_path']) && $options['reference_path'] !== '') {
            $refPath = $policy->resolveInputPath($options['reference_path'], false);
            $ssimRes = ($this->executor)(FfmpegPipelineBuilder::buildReferenceQualityCommand($this->ffmpegBin, $inputPath, $refPath, 'ssim'));
            $psnrRes = ($this->executor)(FfmpegPipelineBuilder::buildReferenceQualityCommand($this->ffmpegBin, $inputPath, $refPath, 'psnr'));

            $ssim = self::parseSsimSummary(($ssimRes['stderr'] ?? '') . "\n" . ($ssimRes['stdout'] ?? ''));
            $psnr = self::parsePsnrSummary(($psnrRes['stderr'] ?? '') . "\n" . ($psnrRes['stdout'] ?? ''));
            if ($ssim !== null) {
                $metrics['ssim_all'] = $ssim;
            }
            if ($psnr !== null) {
                $metrics['psnr_average_db'] = $psnr;
            }
        }

        return new AnalysisResult(
            analyzerId: self::ID,
            kind: 'frame_quality',
            passed: $warnings === [],
            metrics: $metrics,
            warnings: $warnings,
            provenance: 'measured',
        );
    }

    /**
     * @return list<string>
     */
    public static function parseFramemd5(string $stdout): array
    {
        $hashes = [];
        $lines = preg_split('/\r?\n/', $stdout) ?: [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $parts = explode(',', $trimmed);
            if (count($parts) >= 6) {
                $hashes[] = trim($parts[5]);
            }
        }

        return $hashes;
    }

    /**
     * @return list<float>
     */
    public static function parseSignalstatsYavg(string $output): array
    {
        $values = [];
        if (preg_match_all('/(?:^|\s)lavfi\.signalstats\.YAVG=([0-9]+(?:\.[0-9]+)?)\r?$/m', $output, $matches) > 0) {
            foreach ($matches[1] as $raw) {
                $values[] = (float) $raw;
            }
        }

        return $values;
    }

    public static function parseSsimSummary(string $output): ?float
    {
        if (preg_match('/\bAll:\s*([0-9]+(?:\.[0-9]+)?)\b/', $output, $match) === 1) {
            return (float) $match[1];
        }

        return null;
    }

    public static function parsePsnrSummary(string $output): ?float
    {
        if (preg_match('/\baverage:\s*(inf|[0-9]+(?:\.[0-9]+)?)\b/i', $output, $match) === 1) {
            return strtolower($match[1]) === 'inf' ? INF : (float) $match[1];
        }

        return null;
    }

    /**
     * @param list<string> $frameHashes
     * @return array{total_frames: int, unique_frames: int, effective_unique_fps: float, max_hold_frames: int, failures: list<string>}
     */
    public static function evaluateFrames(
        array $frameHashes,
        float $captureFps,
        float $slowMoFactor = 1.0,
        float $minUniqueFps = 22.0,
        int $maxHoldFrames = 2,
    ): array {
        if ($captureFps <= 0.0 || $slowMoFactor <= 0.0) {
            throw new InvalidArgumentException('captureFps and slowMoFactor must be positive.');
        }

        $total = count($frameHashes);
        if ($total === 0) {
            return [
                'total_frames' => 0,
                'unique_frames' => 0,
                'effective_unique_fps' => 0.0,
                'max_hold_frames' => 0,
                'failures' => ['No decoded frames present in media.'],
            ];
        }

        $unique = 1;
        $hold = 0;
        $maxHold = 0;
        $prev = $frameHashes[0];

        for ($i = 1; $i < $total; $i++) {
            $curr = $frameHashes[$i];
            if ($curr === $prev) {
                $hold++;
                if ($hold > $maxHold) {
                    $maxHold = $hold;
                }
            } else {
                $unique++;
                $hold = 0;
                $prev = $curr;
            }
        }

        $effectiveDuration = ($total / $captureFps) * $slowMoFactor;
        $effectiveUniqueFps = $effectiveDuration > 0.0 ? ($unique / $effectiveDuration) : 0.0;

        $failures = [];
        if ($effectiveUniqueFps < $minUniqueFps) {
            $failures[] = sprintf('Effective unique FPS %.2f is below minimum %.2f.', $effectiveUniqueFps, $minUniqueFps);
        }
        if ($maxHold > $maxHoldFrames) {
            $failures[] = sprintf('Max duplicate-frame hold %d exceeds limit %d.', $maxHold, $maxHoldFrames);
        }

        return [
            'total_frames' => $total,
            'unique_frames' => $unique,
            'effective_unique_fps' => $effectiveUniqueFps,
            'max_hold_frames' => $maxHold,
            'failures' => $failures,
        ];
    }

    /**
     * @param list<float> $lumaSeries
     * @return array{peak_flashes_per_second: float, violations: int, failures: list<string>}
     */
    public static function evaluateFlashRate(
        array $lumaSeries,
        float $playbackFps,
        float $maxFlashesPerSecond = 3.0,
        float $lumaDeltaThreshold = 20.0,
    ): array {
        if ($playbackFps <= 0.0) {
            throw new InvalidArgumentException('playbackFps must be positive.');
        }

        $n = count($lumaSeries);
        if ($n < 3) {
            return ['peak_flashes_per_second' => 0.0, 'violations' => 0, 'failures' => []];
        }

        $transitionTimes = [];
        $lastDir = 0;
        $anchor = $lumaSeries[0];

        for ($i = 1; $i < $n; $i++) {
            $delta = $lumaSeries[$i] - $anchor;
            if ($delta >= $lumaDeltaThreshold) {
                if ($lastDir !== 1) {
                    $transitionTimes[] = $i / $playbackFps;
                    $lastDir = 1;
                }
                $anchor = $lumaSeries[$i];
            } elseif ($delta <= -$lumaDeltaThreshold) {
                if ($lastDir !== -1) {
                    $transitionTimes[] = $i / $playbackFps;
                    $lastDir = -1;
                }
                $anchor = $lumaSeries[$i];
            }
        }

        $peak = 0.0;
        $violations = 0;
        $tCount = count($transitionTimes);
        $left = 0;

        for ($right = 0; $right < $tCount; $right++) {
            while (($transitionTimes[$right] - $transitionTimes[$left]) > 1.0) {
                $left++;
            }
            $flashesInWindow = ($right - $left + 1) / 2.0;
            if ($flashesInWindow > $peak) {
                $peak = $flashesInWindow;
            }
            if ($flashesInWindow > $maxFlashesPerSecond) {
                $violations++;
            }
        }

        $failures = [];
        if ($violations > 0) {
            $failures[] = sprintf(
                'Peak flash rate %.2f flashes/s exceeds safe limit %.2f flashes/s (%d violating window(s)).',
                $peak,
                $maxFlashesPerSecond,
                $violations,
            );
        }

        return [
            'peak_flashes_per_second' => $peak,
            'violations' => $violations,
            'failures' => $failures,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Job;

use Closure;
use InvalidArgumentException;
use React\Promise\PromiseInterface;
use RuntimeException;
use Throwable;
use Valgorithms\Rigmesh\Jobs\JobExecutionContext;
use Valgorithms\Rigmesh\Jobs\JobRunnerInterface;
use Valgorithms\Rigmesh\Jobs\RunnerRegistry;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Video\Analysis\AnalyzerRegistry;
use Valgorithms\Rigmesh\Video\Analysis\FrameQualityAnalyzer;
use Valgorithms\Rigmesh\Video\Analysis\OpticalVibrationAnalyzer;
use Valgorithms\Rigmesh\Video\Analysis\SceneCutAnalyzer;
use Valgorithms\Rigmesh\Video\Pipeline\ChunkPlanner;
use Valgorithms\Rigmesh\Video\Pipeline\FfmpegPipelineBuilder;
use Valgorithms\Rigmesh\Video\Pipeline\TranscodeSpec;
use Valgorithms\Rigmesh\Video\Policy\VideoPolicy;
use Valgorithms\Rigmesh\Video\Probe\CodecCapabilityProbe;
use Valgorithms\Rigmesh\Video\Probe\MediaProbe;
use Valgorithms\Rigmesh\Video\Process\ProcessCapture;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * `rigmesh-jobs` runner executing `video.*` workloads under VideoPolicy confinement.
 */
final class VideoJobRunner implements JobRunnerInterface
{
    /** @var list<string> */
    public const array WORKLOADS = [
        'video.probe',
        'video.codecs',
        'video.transcode',
        'video.chunk_plan',
        'video.extract_frames',
        'video.extract_audio',
        'video.mux_audio',
        'video.concat',
        'video.contact_sheet',
        'video.analyze',
    ];

    private readonly VideoPolicy $policy;

    private readonly AnalyzerRegistry $analyzers;

    /** @var Closure(list<string>): array{exit_code: int, stdout: string, stderr: string} */
    private readonly Closure $executor;

    /**
     * @param (callable(list<string>): array{exit_code: int, stdout: string, stderr: string})|null $executor
     */
    public function __construct(
        private readonly string $ffmpegBin = 'ffmpeg',
        private readonly string $ffprobeBin = 'ffprobe',
        ?VideoPolicy $policy = null,
        ?AnalyzerRegistry $analyzers = null,
        private readonly OsEnvironment $osEnv = OsEnvironment::Unknown,
        ?callable $executor = null,
    ) {
        $this->policy = $policy ?? VideoPolicy::default();
        $this->executor = $executor !== null
            ? ($executor instanceof Closure ? $executor : Closure::fromCallable($executor))
            : static fn (array $argv): array => ProcessCapture::run($argv);

        if ($analyzers !== null) {
            $this->analyzers = $analyzers;
        } else {
            $this->analyzers = new AnalyzerRegistry();
            $this->analyzers->register(new SceneCutAnalyzer($this->ffmpegBin, $this->executor));
            $this->analyzers->register(new FrameQualityAnalyzer($this->ffmpegBin, $this->executor));
            $this->analyzers->register(new OpticalVibrationAnalyzer(executor: $this->executor));
        }
    }

    /**
     * @param (callable(list<string>): array{exit_code: int, stdout: string, stderr: string})|null $executor
     */
    public static function registerAll(
        RunnerRegistry $registry,
        string $ffmpegBin = 'ffmpeg',
        string $ffprobeBin = 'ffprobe',
        ?VideoPolicy $policy = null,
        ?AnalyzerRegistry $analyzers = null,
        OsEnvironment $osEnv = OsEnvironment::Unknown,
        ?callable $executor = null,
    ): self {
        $runner = new self($ffmpegBin, $ffprobeBin, $policy, $analyzers, $osEnv, $executor);
        foreach (self::WORKLOADS as $workloadId) {
            $registry->register($workloadId, $runner);
        }

        return $runner;
    }

    public function policy(): VideoPolicy
    {
        return $this->policy;
    }

    public function analyzers(): AnalyzerRegistry
    {
        return $this->analyzers;
    }

    public function execute(JobExecutionContext $context): PromiseInterface
    {
        try {
            return resolve(match ($context->workloadId) {
                'video.probe' => $this->runProbe($context),
                'video.codecs' => $this->runCodecs($context),
                'video.transcode' => $this->runTranscode($context),
                'video.chunk_plan' => $this->runChunkPlan($context),
                'video.extract_frames' => $this->runExtractFrames($context),
                'video.extract_audio' => $this->runExtractAudio($context),
                'video.mux_audio' => $this->runMuxAudio($context),
                'video.concat' => $this->runConcat($context),
                'video.contact_sheet' => $this->runContactSheet($context),
                'video.analyze' => $this->runAnalyze($context),
                default => throw new InvalidArgumentException("Unsupported video workload: '{$context->workloadId}'."),
            });
        } catch (Throwable $e) {
            return reject($e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function runProbe(JobExecutionContext $context): array
    {
        $input = $this->policy->resolveInputPath(self::requireString($context->params, 'input_path'));
        $info = MediaProbe::probe($input, $this->ffprobeBin, fn (array $argv): string => $this->runOrFail($argv));
        $data = $info->toArray();
        $context->attachArtifact(['kind' => 'video_probe', ...$data]);
        $context->log("Probed media format '{$info->formatName}' ({$info->durationSeconds}s).");

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function runCodecs(JobExecutionContext $context): array
    {
        $report = CodecCapabilityProbe::probeHost($this->osEnv, $this->ffmpegBin, $this->executor);
        $data = $report->toArray();
        $context->attachArtifact(['kind' => 'video_codecs', ...$data]);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function runTranscode(JobExecutionContext $context): array
    {
        $p = $context->params;
        $input = $this->policy->resolveInputPath(self::requireString($p, 'input_path'));
        $output = $this->policy->resolveOutputPath(self::requireString($p, 'output_path'));
        $specData = isset($p['spec']) && is_array($p['spec']) ? $p['spec'] : [];
        $spec = TranscodeSpec::fromArray($specData);

        $this->policy->assertDimensionsAllowed($spec->width, $spec->height);
        $this->policy->assertBitrateAllowed($spec->videoBitrateKbps);
        if ($spec->durationSeconds !== null) {
            $this->policy->assertDurationAllowed($spec->durationSeconds);
        }

        $cmd = FfmpegPipelineBuilder::buildTranscodeCommand($this->ffmpegBin, $input, $output, $spec);
        $this->runOrFail($cmd);

        $meta = [
            'kind' => 'transcoded_video',
            'video_codec' => $spec->videoCodec,
            'audio_codec' => $spec->audioCodec,
            'provenance' => 'measured',
        ];
        $context->attachArtifact($meta);
        $context->log("Transcoded media using {$spec->videoCodec}.");

        return ['ok' => true, ...$meta];
    }

    /**
     * @return array<string, mixed>
     */
    private function runChunkPlan(JobExecutionContext $context): array
    {
        $p = $context->params;
        $totalDuration = isset($p['total_duration_seconds']) ? (float) $p['total_duration_seconds'] : 0.0;
        $targetChunk = isset($p['chunk_seconds']) ? (float) $p['chunk_seconds'] : 10.0;
        $peers = [];
        if (isset($p['peer_ids']) && is_array($p['peer_ids'])) {
            foreach ($p['peer_ids'] as $peer) {
                if (is_string($peer) && $peer !== '') {
                    $peers[] = $peer;
                }
            }
        }

        $this->policy->assertDurationAllowed($totalDuration);

        if (isset($p['keyframe_timestamps']) && is_array($p['keyframe_timestamps'])) {
            $kfs = array_values(array_map('floatval', $p['keyframe_timestamps']));
            $chunks = ChunkPlanner::planAtKeyframes($totalDuration, $kfs, $targetChunk, $peers, $this->policy->maxChunks);
            $mode = 'keyframe';
        } elseif (isset($p['input_path']) && is_string($p['input_path']) && $p['input_path'] !== '') {
            $input = $this->policy->resolveInputPath($p['input_path']);
            $kfs = MediaProbe::probeKeyframes($input, $this->ffprobeBin, fn (array $argv): string => $this->runOrFail($argv));
            $chunks = ChunkPlanner::planAtKeyframes($totalDuration, $kfs, $targetChunk, $peers, $this->policy->maxChunks);
            $mode = 'keyframe';
        } else {
            $chunks = ChunkPlanner::planFixedDuration($totalDuration, $targetChunk, $peers, $this->policy->maxChunks);
            $mode = 'fixed';
        }

        $plan = ChunkPlanner::toPlanArray($chunks, $mode, $totalDuration);
        $context->attachArtifact(['kind' => 'chunk_plan', ...$plan]);

        return $plan;
    }

    /**
     * @return array<string, mixed>
     */
    private function runExtractFrames(JobExecutionContext $context): array
    {
        $p = $context->params;
        $input = $this->policy->resolveInputPath(self::requireString($p, 'input_path'));
        $output = $this->policy->resolveOutputPath(self::requireString($p, 'output_path'));
        $mode = isset($p['mode']) && is_string($p['mode']) ? $p['mode'] : 'png';
        $pixelFormat = isset($p['pixel_format']) && is_string($p['pixel_format']) ? $p['pixel_format'] : 'rgb24';
        $fps = isset($p['fps']) ? (float) $p['fps'] : null;
        $maxFrames = isset($p['max_frames']) ? (int) $p['max_frames'] : null;
        $startSeconds = isset($p['start_seconds']) ? (float) $p['start_seconds'] : null;
        $durationSeconds = isset($p['duration_seconds']) ? (float) $p['duration_seconds'] : null;

        if ($mode === 'rawvideo' || $maxFrames !== null) {
            $this->policy->assertRawFrameCountAllowed($maxFrames ?? 1);
        }

        $cmd = FfmpegPipelineBuilder::buildExtractFramesCommand(
            ffmpegBin: $this->ffmpegBin,
            inputPath: $input,
            outputPatternOrFile: $output,
            mode: $mode,
            pixelFormat: $pixelFormat,
            fps: $fps,
            maxFrames: $maxFrames,
            startSeconds: $startSeconds,
            durationSeconds: $durationSeconds,
        );
        $this->runOrFail($cmd);

        $meta = ['kind' => 'extracted_frames', 'mode' => $mode, 'pixel_format' => $pixelFormat, 'provenance' => 'measured'];
        $context->attachArtifact($meta);

        return ['ok' => true, ...$meta];
    }

    /**
     * @return array<string, mixed>
     */
    private function runExtractAudio(JobExecutionContext $context): array
    {
        $p = $context->params;
        $input = $this->policy->resolveInputPath(self::requireString($p, 'input_path'));
        $output = $this->policy->resolveOutputPath(self::requireString($p, 'output_path'));
        $codec = isset($p['codec']) && is_string($p['codec']) ? $p['codec'] : 'pcm_s16le';
        $sampleRate = isset($p['sample_rate']) ? (int) $p['sample_rate'] : 48000;
        $channels = isset($p['channels']) ? (int) $p['channels'] : 2;

        $cmd = FfmpegPipelineBuilder::buildExtractAudioCommand($this->ffmpegBin, $input, $output, $codec, $sampleRate, $channels);
        $this->runOrFail($cmd);

        $meta = ['kind' => 'extracted_audio', 'codec' => $codec, 'sample_rate' => $sampleRate, 'channels' => $channels, 'provenance' => 'measured'];
        $context->attachArtifact($meta);

        return ['ok' => true, ...$meta];
    }

    /**
     * @return array<string, mixed>
     */
    private function runMuxAudio(JobExecutionContext $context): array
    {
        $p = $context->params;
        $videoIn = $this->policy->resolveInputPath(self::requireString($p, 'video_input_path'));
        $audioIn = $this->policy->resolveInputPath(self::requireString($p, 'audio_input_path'));
        $output = $this->policy->resolveOutputPath(self::requireString($p, 'output_path'));
        $videoCodec = isset($p['video_codec']) && is_string($p['video_codec']) ? $p['video_codec'] : 'copy';
        $audioCodec = isset($p['audio_codec']) && is_string($p['audio_codec']) ? $p['audio_codec'] : 'aac';
        $offset = isset($p['audio_offset_seconds']) ? (float) $p['audio_offset_seconds'] : null;
        $shortest = isset($p['shortest']) ? (bool) $p['shortest'] : true;

        $cmd = FfmpegPipelineBuilder::buildMuxAudioCommand($this->ffmpegBin, $videoIn, $audioIn, $output, $videoCodec, $audioCodec, $offset, $shortest);
        $this->runOrFail($cmd);

        $meta = ['kind' => 'muxed_video', 'video_codec' => $videoCodec, 'audio_codec' => $audioCodec, 'provenance' => 'measured'];
        $context->attachArtifact($meta);

        return ['ok' => true, ...$meta];
    }

    /**
     * @return array<string, mixed>
     */
    private function runConcat(JobExecutionContext $context): array
    {
        $p = $context->params;
        $listFile = $this->policy->resolveInputPath(self::requireString($p, 'concat_list_file'));
        $output = $this->policy->resolveOutputPath(self::requireString($p, 'output_path'));
        $streamCopy = isset($p['stream_copy']) ? (bool) $p['stream_copy'] : true;
        $reencodeSpec = isset($p['spec']) && is_array($p['spec']) ? TranscodeSpec::fromArray($p['spec']) : null;

        $cmd = FfmpegPipelineBuilder::buildConcatCommand($this->ffmpegBin, $listFile, $output, $streamCopy, $reencodeSpec);
        $this->runOrFail($cmd);

        $meta = ['kind' => 'concatenated_video', 'stream_copy' => $streamCopy && $reencodeSpec === null, 'provenance' => 'measured'];
        $context->attachArtifact($meta);

        return ['ok' => true, ...$meta];
    }

    /**
     * @return array<string, mixed>
     */
    private function runContactSheet(JobExecutionContext $context): array
    {
        $p = $context->params;
        $input = $this->policy->resolveInputPath(self::requireString($p, 'input_path'));
        $output = $this->policy->resolveOutputPath(self::requireString($p, 'output_path'));
        $columns = isset($p['columns']) ? (int) $p['columns'] : 4;
        $rows = isset($p['rows']) ? (int) $p['rows'] : 3;
        $tileWidth = isset($p['tile_width']) ? (int) $p['tile_width'] : 480;
        $interval = isset($p['interval_seconds']) ? (float) $p['interval_seconds'] : 1.0;

        $cmd = FfmpegPipelineBuilder::buildContactSheetCommand($this->ffmpegBin, $input, $output, $columns, $rows, $tileWidth, $interval);
        $this->runOrFail($cmd);

        $meta = ['kind' => 'contact_sheet', 'columns' => $columns, 'rows' => $rows, 'provenance' => 'measured'];
        $context->attachArtifact($meta);

        return ['ok' => true, ...$meta];
    }

    /**
     * @return array<string, mixed>
     */
    private function runAnalyze(JobExecutionContext $context): array
    {
        $p = $context->params;
        $analyzerId = self::requireString($p, 'analyzer');
        $input = self::requireString($p, 'input_path');
        $options = isset($p['options']) && is_array($p['options']) ? $p['options'] : [];

        $result = $this->analyzers->run($analyzerId, $input, $options, $this->policy);
        $data = $result->toSanitizedArray();
        $context->attachArtifact(['kind' => 'video_analysis', ...$data]);
        $context->log("Analyzer '{$analyzerId}' completed (passed=" . ($result->passed ? 'true' : 'false') . ').');

        return $data;
    }

    /**
     * @param list<string> $argv
     */
    private function runOrFail(array $argv): string
    {
        $res = ($this->executor)($argv);
        if (($res['exit_code'] ?? 1) !== 0) {
            $err = trim((string) ($res['stderr'] ?? ''));
            throw new RuntimeException(
                sprintf('Command %s failed (exit %d)%s', basename($argv[0]), (int) ($res['exit_code'] ?? 1), $err !== '' ? ": {$err}" : '.'),
            );
        }

        return (string) ($res['stdout'] ?? '');
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function requireString(array $params, string $key): string
    {
        $val = $params[$key] ?? null;
        if (!is_string($val) || trim($val) === '' || str_contains($val, "\0")) {
            throw new RuntimeException("Missing or invalid parameter '{$key}'.");
        }

        return $val;
    }
}

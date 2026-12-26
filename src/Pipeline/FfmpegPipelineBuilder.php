<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Pipeline;

use InvalidArgumentException;

/**
 * Shell-free array-form ffmpeg command builders for transcoding, lossless/raw frame extraction,
 * audio demux/mux, concatenation, contact sheets, scene detection, and quality probing.
 */
final class FfmpegPipelineBuilder
{
    /** @var list<string> */
    public const array FRAME_MODES = ['png', 'tiff', 'rawvideo'];

    /** @var list<string> */
    public const array EXTRACT_AUDIO_CODECS = ['pcm_s16le', 'pcm_f32le', 'flac', 'libopus', 'aac', 'copy'];

    /** @var list<string> */
    public const array QUALITY_METRICS = ['ssim', 'psnr'];

    /**
     * @return list<string>
     */
    public static function buildTranscodeCommand(
        string $ffmpegBin,
        string $inputPath,
        string $outputPath,
        TranscodeSpec $spec,
    ): array {
        self::assertArg($ffmpegBin, 'ffmpegBin');
        self::assertArg($inputPath, 'inputPath');
        self::assertArg($outputPath, 'outputPath');

        if ($spec->videoCodec === 'copy' && $spec->hasVideoFilters()) {
            throw new InvalidArgumentException('Cannot apply crop/scale/speed filters when videoCodec is copy.');
        }

        $cmd = [$ffmpegBin, '-y', '-hide_banner', '-loglevel', 'error'];

        if ($spec->hwAccel !== 'none') {
            $cmd[] = '-hwaccel';
            $cmd[] = $spec->hwAccel;
        }
        if ($spec->startSeconds !== null) {
            $cmd[] = '-ss';
            $cmd[] = sprintf('%.6F', $spec->startSeconds);
        }

        $cmd[] = '-i';
        $cmd[] = $inputPath;

        if ($spec->durationSeconds !== null) {
            $cmd[] = '-t';
            $cmd[] = sprintf('%.6F', $spec->durationSeconds);
        }

        $filters = [];
        if ($spec->crop !== null) {
            $filters[] = sprintf(
                'crop=%d:%d:%d:%d',
                $spec->crop['width'],
                $spec->crop['height'],
                $spec->crop['x'],
                $spec->crop['y'],
            );
        }
        if ($spec->width !== null && $spec->height !== null) {
            $filters[] = sprintf('scale=%d:%d:flags=%s', $spec->width, $spec->height, $spec->scaleAlgorithm);
        }
        if ($spec->speedFactor !== null) {
            $filters[] = sprintf('setpts=PTS/%.6F', $spec->speedFactor);
        }
        if ($filters !== []) {
            $cmd[] = '-vf';
            $cmd[] = implode(',', $filters);
        }
        if ($spec->fps !== null && $spec->videoCodec !== 'copy') {
            $cmd[] = '-r';
            $cmd[] = sprintf('%.6F', $spec->fps);
        }

        array_push($cmd, ...self::videoCodecArgs($spec));

        if ($spec->audioCodec === 'none') {
            $cmd[] = '-an';
        } elseif ($spec->audioCodec === 'copy') {
            $cmd[] = '-c:a';
            $cmd[] = 'copy';
        } elseif (str_starts_with($spec->audioCodec, 'pcm_') || $spec->audioCodec === 'flac') {
            $cmd[] = '-c:a';
            $cmd[] = $spec->audioCodec;
        } else {
            $cmd[] = '-c:a';
            $cmd[] = $spec->audioCodec;
            $cmd[] = '-b:a';
            $cmd[] = $spec->audioBitrateKbps . 'k';
        }

        $cmd[] = $outputPath;

        return array_values($cmd);
    }

    /**
     * Extract video/still frames losslessly (PNG/TIFF) or as uncompressed rawvideo
     * so signal-sensitive optical/forensic analyzers receive un-recompressed samples.
     *
     * @return list<string>
     */
    public static function buildExtractFramesCommand(
        string $ffmpegBin,
        string $inputPath,
        string $outputPatternOrFile,
        string $mode = 'png',
        string $pixelFormat = 'rgb24',
        ?float $fps = null,
        ?int $maxFrames = null,
        ?float $startSeconds = null,
        ?float $durationSeconds = null,
    ): array {
        self::assertArg($ffmpegBin, 'ffmpegBin');
        self::assertArg($inputPath, 'inputPath');
        self::assertArg($outputPatternOrFile, 'outputPatternOrFile');

        if (!in_array($mode, self::FRAME_MODES, true)) {
            throw new InvalidArgumentException("Unsupported frame extraction mode: '{$mode}'.");
        }
        if (preg_match('/^[A-Za-z0-9_]{3,24}$/D', $pixelFormat) !== 1) {
            throw new InvalidArgumentException("Invalid pixelFormat: '{$pixelFormat}'.");
        }
        if ($fps !== null && (!is_finite($fps) || $fps <= 0.0 || $fps > 240.0)) {
            throw new InvalidArgumentException('fps must be between 0 (exclusive) and 240.');
        }
        if ($maxFrames !== null && $maxFrames < 1) {
            throw new InvalidArgumentException('maxFrames must be >= 1.');
        }
        if ($startSeconds !== null && (!is_finite($startSeconds) || $startSeconds < 0.0)) {
            throw new InvalidArgumentException('startSeconds must be finite and >= 0.');
        }
        if ($durationSeconds !== null && (!is_finite($durationSeconds) || $durationSeconds <= 0.0)) {
            throw new InvalidArgumentException('durationSeconds must be finite and > 0.');
        }

        $cmd = [$ffmpegBin, '-y', '-hide_banner', '-loglevel', 'error'];
        if ($startSeconds !== null) {
            $cmd[] = '-ss';
            $cmd[] = sprintf('%.6F', $startSeconds);
        }
        $cmd[] = '-i';
        $cmd[] = $inputPath;
        if ($durationSeconds !== null) {
            $cmd[] = '-t';
            $cmd[] = sprintf('%.6F', $durationSeconds);
        }

        $cmd[] = '-map';
        $cmd[] = '0:v:0';
        if ($fps !== null) {
            $cmd[] = '-vf';
            $cmd[] = sprintf('fps=%.6F', $fps);
        }
        if ($maxFrames !== null) {
            $cmd[] = '-frames:v';
            $cmd[] = (string) $maxFrames;
        }

        if ($mode === 'rawvideo') {
            $cmd[] = '-f';
            $cmd[] = 'rawvideo';
            $cmd[] = '-pix_fmt';
            $cmd[] = $pixelFormat;
        } else {
            $cmd[] = '-pix_fmt';
            $cmd[] = $pixelFormat;
        }

        $cmd[] = $outputPatternOrFile;

        return array_values($cmd);
    }

    /**
     * @return list<string>
     */
    public static function buildExtractAudioCommand(
        string $ffmpegBin,
        string $inputPath,
        string $outputPath,
        string $codec = 'pcm_s16le',
        int $sampleRate = 48000,
        int $channels = 2,
    ): array {
        self::assertArg($ffmpegBin, 'ffmpegBin');
        self::assertArg($inputPath, 'inputPath');
        self::assertArg($outputPath, 'outputPath');

        if (!in_array($codec, self::EXTRACT_AUDIO_CODECS, true)) {
            throw new InvalidArgumentException("Unsupported audio extraction codec: '{$codec}'.");
        }
        if ($sampleRate < 8000 || $sampleRate > 192000) {
            throw new InvalidArgumentException('sampleRate must be between 8000 and 192000.');
        }
        if ($channels < 1 || $channels > 16) {
            throw new InvalidArgumentException('channels must be between 1 and 16.');
        }

        $cmd = [
            $ffmpegBin, '-y', '-hide_banner', '-loglevel', 'error',
            '-i', $inputPath,
            '-vn',
            '-c:a', $codec,
        ];
        if ($codec !== 'copy') {
            $cmd[] = '-ar';
            $cmd[] = (string) $sampleRate;
            $cmd[] = '-ac';
            $cmd[] = (string) $channels;
        }
        $cmd[] = $outputPath;

        return $cmd;
    }

    /**
     * @return list<string>
     */
    public static function buildMuxAudioCommand(
        string $ffmpegBin,
        string $videoInputPath,
        string $audioInputPath,
        string $outputPath,
        string $videoCodec = 'copy',
        string $audioCodec = 'aac',
        ?float $audioOffsetSeconds = null,
        bool $shortest = true,
    ): array {
        self::assertArg($ffmpegBin, 'ffmpegBin');
        self::assertArg($videoInputPath, 'videoInputPath');
        self::assertArg($audioInputPath, 'audioInputPath');
        self::assertArg($outputPath, 'outputPath');

        if (!in_array($videoCodec, TranscodeSpec::VIDEO_CODECS, true)) {
            throw new InvalidArgumentException("Unsupported videoCodec: '{$videoCodec}'.");
        }
        if (!in_array($audioCodec, TranscodeSpec::AUDIO_CODECS, true) || $audioCodec === 'none') {
            throw new InvalidArgumentException("Unsupported audioCodec: '{$audioCodec}'.");
        }
        if ($audioOffsetSeconds !== null && (!is_finite($audioOffsetSeconds) || $audioOffsetSeconds < 0.0)) {
            throw new InvalidArgumentException('audioOffsetSeconds must be finite and >= 0.');
        }

        $cmd = [
            $ffmpegBin, '-y', '-hide_banner', '-loglevel', 'error',
            '-i', $videoInputPath,
        ];
        if ($audioOffsetSeconds !== null && $audioOffsetSeconds > 0.0) {
            $cmd[] = '-ss';
            $cmd[] = sprintf('%.3f', $audioOffsetSeconds);
        }
        $cmd[] = '-i';
        $cmd[] = $audioInputPath;
        $cmd[] = '-map';
        $cmd[] = '0:v:0';
        $cmd[] = '-map';
        $cmd[] = '1:a:0';
        $cmd[] = '-c:v';
        $cmd[] = $videoCodec;
        $cmd[] = '-c:a';
        $cmd[] = $audioCodec;
        if ($shortest) {
            $cmd[] = '-shortest';
        }
        $cmd[] = $outputPath;

        return $cmd;
    }

    /**
     * @return list<string>
     */
    public static function buildConcatCommand(
        string $ffmpegBin,
        string $concatListFile,
        string $outputPath,
        bool $streamCopy = true,
        ?TranscodeSpec $reencodeSpec = null,
    ): array {
        self::assertArg($ffmpegBin, 'ffmpegBin');
        self::assertArg($concatListFile, 'concatListFile');
        self::assertArg($outputPath, 'outputPath');

        $cmd = [
            $ffmpegBin, '-y', '-hide_banner', '-loglevel', 'error',
            '-f', 'concat',
            '-safe', '0',
            '-i', $concatListFile,
        ];

        if ($streamCopy && $reencodeSpec === null) {
            $cmd[] = '-c';
            $cmd[] = 'copy';
        } else {
            $spec = $reencodeSpec ?? new TranscodeSpec();
            array_push($cmd, ...self::videoCodecArgs($spec));
            if ($spec->audioCodec === 'none') {
                $cmd[] = '-an';
            } else {
                $cmd[] = '-c:a';
                $cmd[] = $spec->audioCodec;
            }
        }

        $cmd[] = $outputPath;

        return array_values($cmd);
    }

    /**
     * @return list<string>
     */
    public static function buildContactSheetCommand(
        string $ffmpegBin,
        string $inputPath,
        string $outputPath,
        int $columns = 4,
        int $rows = 3,
        int $tileWidth = 480,
        float $intervalSeconds = 1.0,
    ): array {
        self::assertArg($ffmpegBin, 'ffmpegBin');
        self::assertArg($inputPath, 'inputPath');
        self::assertArg($outputPath, 'outputPath');

        if ($columns < 1 || $rows < 1 || $tileWidth < 64) {
            throw new InvalidArgumentException('Invalid contact sheet geometry.');
        }
        if (!is_finite($intervalSeconds) || $intervalSeconds <= 0.0) {
            throw new InvalidArgumentException('intervalSeconds must be positive.');
        }

        $filter = sprintf(
            'fps=1/%.4F,scale=%d:-1:flags=neighbor,tile=%dx%d',
            $intervalSeconds,
            $tileWidth,
            $columns,
            $rows,
        );

        return [
            $ffmpegBin, '-y', '-hide_banner', '-loglevel', 'error',
            '-i', $inputPath,
            '-vf', $filter,
            '-frames:v', '1',
            $outputPath,
        ];
    }

    /**
     * @return list<string>
     */
    public static function buildSceneDetectCommand(string $ffmpegBin, string $inputPath, float $threshold = 0.35): array
    {
        self::assertArg($ffmpegBin, 'ffmpegBin');
        self::assertArg($inputPath, 'inputPath');
        if (!is_finite($threshold) || $threshold <= 0.0 || $threshold > 1.0) {
            throw new InvalidArgumentException('threshold must be between 0 (exclusive) and 1.');
        }

        return [
            $ffmpegBin, '-hide_banner', '-loglevel', 'info',
            '-i', $inputPath,
            '-vf', sprintf("select='gt(scene,%.4F)',showinfo", $threshold),
            '-f', 'null',
            '-',
        ];
    }

    /**
     * @return list<string>
     */
    public static function buildFrameMd5Command(string $ffmpegBin, string $inputPath): array
    {
        self::assertArg($ffmpegBin, 'ffmpegBin');
        self::assertArg($inputPath, 'inputPath');

        return [
            $ffmpegBin, '-hide_banner', '-loglevel', 'error',
            '-i', $inputPath,
            '-map', '0:v:0',
            '-f', 'framemd5',
            '-',
        ];
    }

    /**
     * @return list<string>
     */
    public static function buildLumaProbeCommand(string $ffmpegBin, string $inputPath): array
    {
        self::assertArg($ffmpegBin, 'ffmpegBin');
        self::assertArg($inputPath, 'inputPath');

        return [
            $ffmpegBin, '-hide_banner', '-loglevel', 'error',
            '-i', $inputPath,
            '-map', '0:v:0',
            '-vf', 'signalstats,metadata=mode=print:file=-',
            '-f', 'null',
            '-',
        ];
    }

    /**
     * Single-pass quality probe emitting per-frame MD5 digests on stdout (`framemd5`)
     * and per-frame mean luma (`lavfi.signalstats.YAVG`) on stderr without temporary files.
     *
     * @return list<string>
     */
    public static function buildCombinedQualityProbeCommand(string $ffmpegBin, string $inputPath): array
    {
        self::assertArg($ffmpegBin, 'ffmpegBin');
        self::assertArg($inputPath, 'inputPath');

        return [
            $ffmpegBin, '-hide_banner', '-loglevel', 'info',
            '-i', $inputPath,
            '-map', '0:v:0',
            '-vf', 'signalstats,metadata=mode=print:key=lavfi.signalstats.YAVG',
            '-f', 'framemd5',
            '-',
        ];
    }

    /**
     * @return list<string>
     */
    public static function buildReferenceQualityCommand(
        string $ffmpegBin,
        string $distortedPath,
        string $referencePath,
        string $metric = 'ssim',
    ): array {
        self::assertArg($ffmpegBin, 'ffmpegBin');
        self::assertArg($distortedPath, 'distortedPath');
        self::assertArg($referencePath, 'referencePath');

        if (!in_array($metric, self::QUALITY_METRICS, true)) {
            throw new InvalidArgumentException("Unsupported reference quality metric: '{$metric}'.");
        }

        return [
            $ffmpegBin, '-hide_banner', '-loglevel', 'info',
            '-i', $distortedPath,
            '-i', $referencePath,
            '-lavfi', $metric,
            '-f', 'null',
            '-',
        ];
    }

    /**
     * @return list<string>
     */
    private static function videoCodecArgs(TranscodeSpec $spec): array
    {
        if ($spec->videoCodec === 'copy') {
            return ['-c:v', 'copy'];
        }
        if ($spec->videoCodec === 'ffv1') {
            return ['-c:v', 'ffv1', '-level', '3', '-pix_fmt', $spec->pixelFormat];
        }
        if ($spec->videoCodec === 'prores_ks') {
            return ['-c:v', 'prores_ks', '-profile:v', '3', '-pix_fmt', 'yuv422p10le'];
        }
        if (str_ends_with($spec->videoCodec, '_nvenc')) {
            $args = ['-c:v', $spec->videoCodec, '-preset', 'p4', '-pix_fmt', $spec->pixelFormat];
            if ($spec->videoBitrateKbps !== null) {
                $args[] = '-b:v';
                $args[] = $spec->videoBitrateKbps . 'k';
            } else {
                $args[] = '-cq';
                $args[] = (string) $spec->crf;
            }

            return $args;
        }

        $args = ['-c:v', $spec->videoCodec, '-preset', $spec->preset, '-pix_fmt', $spec->pixelFormat];
        if ($spec->videoBitrateKbps !== null) {
            $args[] = '-b:v';
            $args[] = $spec->videoBitrateKbps . 'k';
        } else {
            $args[] = '-crf';
            $args[] = (string) $spec->crf;
        }
        if ($spec->videoCodec === 'libx264' || $spec->videoCodec === 'libx265') {
            $args[] = '-movflags';
            $args[] = '+faststart';
        }

        return $args;
    }

    private static function assertArg(string $value, string $name): void
    {
        if (trim($value) === '' || str_contains($value, "\0")) {
            throw new InvalidArgumentException("{$name} must be a non-empty string without NUL bytes.");
        }
    }
}

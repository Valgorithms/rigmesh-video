<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Probe;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Valgorithms\Rigmesh\Video\Process\ProcessCapture;

/**
 * Shell-free ffprobe command builders and strict JSON/CSV output parsers
 * covering video files, audio tracks, GOP keyframes, and still images.
 */
final class MediaProbe
{
    /** @var list<string> */
    private const array STILL_IMAGE_FORMATS = [
        'image2',
        'png_pipe',
        'jpeg_pipe',
        'mjpeg',
        'webp_pipe',
        'bmp_pipe',
        'tiff_pipe',
        'pgm_pipe',
        'ppm_pipe',
    ];

    /** @var list<string> */
    private const array STILL_IMAGE_CODECS = [
        'png',
        'mjpeg',
        'webp',
        'bmp',
        'tiff',
        'pgm',
        'ppm',
    ];

    /**
     * @return list<string>
     */
    public static function buildProbeCommand(string $ffprobeBin, string $inputPath): array
    {
        self::assertNonEmpty($ffprobeBin, 'ffprobeBin');
        self::assertNonEmpty($inputPath, 'inputPath');

        return [
            $ffprobeBin,
            '-v', 'error',
            '-print_format', 'json',
            '-show_format',
            '-show_streams',
            $inputPath,
        ];
    }

    /**
     * @return list<string>
     */
    public static function buildKeyframeProbeCommand(string $ffprobeBin, string $inputPath): array
    {
        self::assertNonEmpty($ffprobeBin, 'ffprobeBin');
        self::assertNonEmpty($inputPath, 'inputPath');

        return [
            $ffprobeBin,
            '-v', 'error',
            '-select_streams', 'v:0',
            '-skip_frame', 'nokey',
            '-show_entries', 'frame=pts_time',
            '-of', 'csv=p=0',
            $inputPath,
        ];
    }

    public static function parseFfprobeJson(string $json, string $provenance = 'measured'): MediaInfo
    {
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid ffprobe JSON output: ' . $e->getMessage(), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('ffprobe JSON root must be an object.');
        }

        $format = isset($decoded['format']) && is_array($decoded['format']) ? $decoded['format'] : [];
        $streams = isset($decoded['streams']) && is_array($decoded['streams']) ? $decoded['streams'] : [];

        $formatName = isset($format['format_name']) && is_string($format['format_name']) ? $format['format_name'] : 'unknown';
        $duration = isset($format['duration']) && is_numeric($format['duration']) ? max(0.0, (float) $format['duration']) : 0.0;
        $sizeBytes = isset($format['size']) && is_numeric($format['size']) ? max(0, (int) $format['size']) : null;
        $bitRate = isset($format['bit_rate']) && is_numeric($format['bit_rate']) ? max(0, (int) $format['bit_rate']) : null;

        $videoStreams = [];
        $audioStreams = [];

        foreach ($streams as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $codecType = isset($stream['codec_type']) && is_string($stream['codec_type']) ? strtolower($stream['codec_type']) : '';
            $index = isset($stream['index']) && is_numeric($stream['index']) ? (int) $stream['index'] : 0;
            $codecName = isset($stream['codec_name']) && is_string($stream['codec_name']) ? $stream['codec_name'] : 'unknown';

            if ($codecType === 'video') {
                $width = isset($stream['width']) && is_numeric($stream['width']) ? (int) $stream['width'] : 0;
                $height = isset($stream['height']) && is_numeric($stream['height']) ? (int) $stream['height'] : 0;
                $pixFmt = isset($stream['pix_fmt']) && is_string($stream['pix_fmt']) ? $stream['pix_fmt'] : null;
                $fps = self::parseFrameRate($stream['avg_frame_rate'] ?? null) ?? self::parseFrameRate($stream['r_frame_rate'] ?? null);
                $frameCount = isset($stream['nb_frames']) && is_numeric($stream['nb_frames']) ? (int) $stream['nb_frames'] : null;
                $sBitRate = isset($stream['bit_rate']) && is_numeric($stream['bit_rate']) ? (int) $stream['bit_rate'] : null;
                $colorSpace = isset($stream['color_space']) && is_string($stream['color_space']) ? $stream['color_space'] : null;
                $rotation = self::extractRotation($stream);

                $videoStreams[] = new VideoStreamInfo(
                    index: $index,
                    codecName: $codecName,
                    width: $width,
                    height: $height,
                    pixelFormat: $pixFmt,
                    fps: $fps,
                    frameCount: $frameCount,
                    bitRate: $sBitRate,
                    rotation: $rotation,
                    colorSpace: $colorSpace,
                );
            } elseif ($codecType === 'audio') {
                $sampleRate = isset($stream['sample_rate']) && is_numeric($stream['sample_rate']) ? (int) $stream['sample_rate'] : null;
                $channels = isset($stream['channels']) && is_numeric($stream['channels']) ? (int) $stream['channels'] : null;
                $sBitRate = isset($stream['bit_rate']) && is_numeric($stream['bit_rate']) ? (int) $stream['bit_rate'] : null;

                $audioStreams[] = new AudioStreamInfo(
                    index: $index,
                    codecName: $codecName,
                    sampleRate: $sampleRate,
                    channels: $channels,
                    bitRate: $sBitRate,
                );
            }
        }

        $isStillImage = self::detectStillImage($formatName, $duration, $videoStreams, $audioStreams);

        return new MediaInfo(
            formatName: $formatName,
            durationSeconds: $duration,
            sizeBytes: $sizeBytes,
            bitRate: $bitRate,
            videoStreams: $videoStreams,
            audioStreams: $audioStreams,
            isStillImage: $isStillImage,
            provenance: $provenance,
        );
    }

    /**
     * Parse ffprobe keyframe CSV stdout into sorted, deduplicated, non-negative timestamps.
     *
     * @return list<float>
     */
    public static function parseKeyframeTimestamps(string $stdout): array
    {
        $values = [];
        $lines = preg_split('/\r?\n/', $stdout) ?: [];
        foreach ($lines as $line) {
            $trimmed = trim($line, " \t,");
            if ($trimmed === '' || !is_numeric($trimmed)) {
                continue;
            }
            $ts = (float) $trimmed;
            if (is_finite($ts) && $ts >= 0.0) {
                $values[] = $ts;
            }
        }

        sort($values, SORT_NUMERIC);
        $deduped = [];
        foreach ($values as $ts) {
            if ($deduped === [] || abs($ts - $deduped[count($deduped) - 1]) > 1e-6) {
                $deduped[] = $ts;
            }
        }

        return $deduped;
    }

    /**
     * @param (callable(list<string>): string)|null $executor
     */
    public static function probe(string $inputPath, string $ffprobeBin = 'ffprobe', ?callable $executor = null): MediaInfo
    {
        $cmd = self::buildProbeCommand($ffprobeBin, $inputPath);
        $stdout = $executor !== null ? (string) $executor($cmd) : ProcessCapture::runOrFail($cmd);

        return self::parseFfprobeJson($stdout, 'measured');
    }

    /**
     * @param (callable(list<string>): string)|null $executor
     * @return list<float>
     */
    public static function probeKeyframes(string $inputPath, string $ffprobeBin = 'ffprobe', ?callable $executor = null): array
    {
        $cmd = self::buildKeyframeProbeCommand($ffprobeBin, $inputPath);
        $stdout = $executor !== null ? (string) $executor($cmd) : ProcessCapture::runOrFail($cmd);

        return self::parseKeyframeTimestamps($stdout);
    }

    public static function parseFrameRate(mixed $raw): ?float
    {
        if (!is_string($raw) && !is_numeric($raw)) {
            return null;
        }
        $str = trim((string) $raw);
        if ($str === '' || $str === '0/0') {
            return null;
        }

        if (str_contains($str, '/')) {
            $parts = explode('/', $str, 2);
            if (!is_numeric($parts[0]) || !is_numeric($parts[1])) {
                return null;
            }
            $num = (float) $parts[0];
            $den = (float) $parts[1];
            if ($den <= 0.0 || $num <= 0.0) {
                return null;
            }

            return $num / $den;
        }

        $val = (float) $str;

        return ($val > 0.0 && is_finite($val)) ? $val : null;
    }

    /**
     * @param array<string, mixed> $stream
     */
    private static function extractRotation(array $stream): int
    {
        if (isset($stream['tags']) && is_array($stream['tags']) && isset($stream['tags']['rotate']) && is_numeric($stream['tags']['rotate'])) {
            return (int) $stream['tags']['rotate'];
        }
        if (isset($stream['side_data_list']) && is_array($stream['side_data_list'])) {
            foreach ($stream['side_data_list'] as $sideData) {
                if (is_array($sideData) && isset($sideData['rotation']) && is_numeric($sideData['rotation'])) {
                    return (int) $sideData['rotation'];
                }
            }
        }

        return 0;
    }

    /**
     * @param list<VideoStreamInfo> $videoStreams
     * @param list<AudioStreamInfo> $audioStreams
     */
    private static function detectStillImage(string $formatName, float $duration, array $videoStreams, array $audioStreams): bool
    {
        if ($videoStreams === [] || $audioStreams !== []) {
            return false;
        }

        $formats = array_map('trim', explode(',', strtolower($formatName)));
        $primary = $videoStreams[0];
        $formatLooksLikeImage = array_intersect($formats, self::STILL_IMAGE_FORMATS) !== [];
        $codecLooksLikeImage = in_array(strtolower($primary->codecName), self::STILL_IMAGE_CODECS, true);
        $singleFrameOrZeroDuration = $primary->frameCount === 1 || $duration <= 0.0;

        return ($formatLooksLikeImage || $codecLooksLikeImage) && $singleFrameOrZeroDuration;
    }

    private static function assertNonEmpty(string $val, string $name): void
    {
        if (trim($val) === '' || str_contains($val, "\0")) {
            throw new InvalidArgumentException("{$name} must be a non-empty string without NUL bytes.");
        }
    }
}

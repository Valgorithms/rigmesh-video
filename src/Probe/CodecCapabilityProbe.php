<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Probe;

use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Video\Process\ProcessCapture;

/**
 * Discovers ffmpeg video/audio encoders, decoders, hwaccels, and key filters.
 */
final class CodecCapabilityProbe
{
    /** @var list<string> */
    public const array VIDEO_ENCODER_CANDIDATES = [
        'hevc_nvenc',
        'h264_nvenc',
        'av1_nvenc',
        'hevc_amf',
        'h264_amf',
        'av1_amf',
        'hevc_qsv',
        'h264_qsv',
        'av1_qsv',
        'hevc_vaapi',
        'h264_vaapi',
        'av1_vaapi',
        'hevc_videotoolbox',
        'h264_videotoolbox',
        'libx264',
        'libx265',
        'libsvtav1',
        'libvpx-vp9',
        'prores_ks',
        'ffv1',
        'rawvideo',
    ];

    /** @var list<string> */
    public const array VIDEO_DECODER_CANDIDATES = [
        'h264',
        'hevc',
        'av1',
        'vp9',
        'prores',
        'ffv1',
        'h264_cuvid',
        'hevc_cuvid',
        'av1_cuvid',
        'h264_qsv',
        'hevc_qsv',
        'rawvideo',
    ];

    /** @var list<string> */
    public const array AUDIO_ENCODER_CANDIDATES = [
        'libopus',
        'opus',
        'aac',
        'flac',
        'pcm_s16le',
        'pcm_f32le',
    ];

    /** @var list<string> */
    public const array HWACCEL_CANDIDATES = [
        'cuda',
        'd3d11va',
        'dxva2',
        'qsv',
        'vaapi',
        'vulkan',
        'videotoolbox',
    ];

    /** @var list<string> */
    public const array FILTER_CANDIDATES = [
        'scale',
        'scale_cuda',
        'scale_d3d11',
        'scale_qsv',
        'scale_vaapi',
        'hwmap',
        'hwupload',
        'signalstats',
        'ssim',
        'psnr',
        'libvmaf',
        'showinfo',
        'select',
        'tile',
    ];

    /**
     * @return array{video_encoders: list<string>, audio_encoders: list<string>}
     */
    public static function parseEncoders(string $output): array
    {
        return [
            'video_encoders' => self::matchCandidates($output, self::VIDEO_ENCODER_CANDIDATES),
            'audio_encoders' => self::matchCandidates($output, self::AUDIO_ENCODER_CANDIDATES),
        ];
    }

    /**
     * @return list<string>
     */
    public static function parseDecoders(string $output): array
    {
        return self::matchCandidates($output, self::VIDEO_DECODER_CANDIDATES);
    }

    /**
     * @return list<string>
     */
    public static function parseHwAccels(string $output): array
    {
        return self::matchCandidates($output, self::HWACCEL_CANDIDATES);
    }

    /**
     * @return list<string>
     */
    public static function parseFilters(string $output): array
    {
        return self::matchCandidates($output, self::FILTER_CANDIDATES);
    }

    public static function buildReport(
        OsEnvironment $osEnv,
        bool $ffmpegAvailable,
        string $encodersOutput = '',
        string $decodersOutput = '',
        string $hwAccelsOutput = '',
        string $filtersOutput = '',
    ): CodecCapabilityReport {
        $encoders = $ffmpegAvailable ? self::parseEncoders($encodersOutput) : ['video_encoders' => [], 'audio_encoders' => []];

        return new CodecCapabilityReport(
            osEnv: $osEnv->value,
            ffmpegAvailable: $ffmpegAvailable,
            videoEncoders: $encoders['video_encoders'],
            videoDecoders: $ffmpegAvailable ? self::parseDecoders($decodersOutput) : [],
            audioEncoders: $encoders['audio_encoders'],
            hwAccels: $ffmpegAvailable ? self::parseHwAccels($hwAccelsOutput) : [],
            filters: $ffmpegAvailable ? self::parseFilters($filtersOutput) : [],
            runtimeProvenance: Provenance::Untested->value,
        );
    }

    /**
     * @param (callable(list<string>): array{exit_code: int, stdout: string, stderr: string})|null $executor
     */
    public static function probeHost(
        OsEnvironment $osEnv,
        string $ffmpegBin = 'ffmpeg',
        ?callable $executor = null,
    ): CodecCapabilityReport {
        $run = $executor ?? static fn (array $argv): array => ProcessCapture::run($argv);

        $enc = $run([$ffmpegBin, '-hide_banner', '-encoders']);
        if (($enc['exit_code'] ?? 1) !== 0) {
            return self::buildReport($osEnv, false);
        }

        $dec = $run([$ffmpegBin, '-hide_banner', '-decoders']);
        $hw = $run([$ffmpegBin, '-hide_banner', '-hwaccels']);
        $flt = $run([$ffmpegBin, '-hide_banner', '-filters']);

        return self::buildReport(
            osEnv: $osEnv,
            ffmpegAvailable: true,
            encodersOutput: ($enc['stdout'] ?? '') . "\n" . ($enc['stderr'] ?? ''),
            decodersOutput: ($dec['exit_code'] ?? 1) === 0 ? (($dec['stdout'] ?? '') . "\n" . ($dec['stderr'] ?? '')) : '',
            hwAccelsOutput: ($hw['exit_code'] ?? 1) === 0 ? (($hw['stdout'] ?? '') . "\n" . ($hw['stderr'] ?? '')) : '',
            filtersOutput: ($flt['exit_code'] ?? 1) === 0 ? (($flt['stdout'] ?? '') . "\n" . ($flt['stderr'] ?? '')) : '',
        );
    }

    /**
     * @param list<string> $candidates
     * @return list<string>
     */
    private static function matchCandidates(string $output, array $candidates): array
    {
        $found = [];
        foreach ($candidates as $name) {
            if (preg_match('/(?<![A-Za-z0-9_-])' . preg_quote($name, '/') . '(?![A-Za-z0-9_-])/', $output) === 1) {
                $found[] = $name;
            }
        }

        return $found;
    }
}

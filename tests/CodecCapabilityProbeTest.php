<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Tests;

use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Video\Probe\CodecCapabilityProbe;

final class CodecCapabilityProbeTest extends TestCase
{
    public function testParsesEncodersDecodersHwAccelsAndFiltersWithUntestedRuntimeProvenance(): void
    {
        $encoders = " V....D libx264\n V....D h264_nvenc\n V....D ffv1\n A....D libopus\n A....D pcm_s16le\n";
        $decoders = " V....D h264\n V....D hevc_cuvid\n";
        $hwaccels = "Hardware acceleration methods:\ncuda\nd3d11va\n";
        $filters = " ... signalstats\n ... ssim\n ... psnr\n ... showinfo\n";

        $report = CodecCapabilityProbe::buildReport(
            OsEnvironment::Windows,
            true,
            $encoders,
            $decoders,
            $hwaccels,
            $filters,
        );

        self::assertTrue($report->ffmpegAvailable);
        self::assertTrue($report->supportsVideoEncoder('h264_nvenc'));
        self::assertTrue($report->supportsAudioEncoder('libopus'));
        self::assertFalse($report->supportsVideoEncoder('av1_nvenc'));
        self::assertSame(['h264', 'hevc_cuvid'], $report->videoDecoders);
        self::assertSame(['cuda', 'd3d11va'], $report->hwAccels);
        self::assertSame(['signalstats', 'ssim', 'psnr', 'showinfo'], $report->filters);
        self::assertSame(Provenance::Untested->value, $report->runtimeProvenance);
    }

    public function testProbeHostReturnsUnavailableWhenEncoderCheckFails(): void
    {
        $report = CodecCapabilityProbe::probeHost(
            OsEnvironment::LinuxNative,
            'ffmpeg',
            static fn (array $argv): array => ['exit_code' => 127, 'stdout' => '', 'stderr' => 'missing'],
        );

        self::assertFalse($report->ffmpegAvailable);
        self::assertSame([], $report->videoEncoders);
        self::assertSame(Provenance::Untested->value, $report->runtimeProvenance);
    }
}

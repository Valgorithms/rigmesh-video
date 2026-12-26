<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Video\Pipeline\FfmpegPipelineBuilder;
use Valgorithms\Rigmesh\Video\Pipeline\TranscodeSpec;

final class FfmpegPipelineBuilderTest extends TestCase
{
    public function testBuildsTranscodeCommandWithCropScaleAndSpeed(): void
    {
        $spec = TranscodeSpec::fromArray([
            'video_codec' => 'libx264',
            'audio_codec' => 'none',
            'crf' => 20,
            'width' => 1280,
            'height' => 720,
            'scale_algorithm' => 'neighbor',
            'crop' => ['x' => 10, 'y' => 20, 'width' => 640, 'height' => 360],
            'speed_factor' => 2.0,
            'start_seconds' => 1.5,
            'duration_seconds' => 5.0,
            'fps' => 30.0,
            'hw_accel' => 'cuda',
        ]);

        $cmd = FfmpegPipelineBuilder::buildTranscodeCommand('ffmpeg', 'in.mp4', 'out.mp4', $spec);

        self::assertSame('ffmpeg', $cmd[0]);
        self::assertContains('-hwaccel', $cmd);
        self::assertContains('cuda', $cmd);
        self::assertContains('crop=640:360:10:20,scale=1280:720:flags=neighbor,setpts=PTS/2.000000', $cmd);
        self::assertContains('-an', $cmd);
        self::assertSame('out.mp4', $cmd[count($cmd) - 1]);
    }

    public function testRejectsCopyWithVideoFilters(): void
    {
        $spec = new TranscodeSpec(videoCodec: 'copy', width: 640, height: 360);

        $this->expectException(InvalidArgumentException::class);
        FfmpegPipelineBuilder::buildTranscodeCommand('ffmpeg', 'in.mp4', 'out.mp4', $spec);
    }

    public function testBuildsRawvideoAndPngFrameExtractionCommands(): void
    {
        $raw = FfmpegPipelineBuilder::buildExtractFramesCommand('ffmpeg', 'in.mp4', 'frames.raw', 'rawvideo', 'gray', 60.0, 120);
        self::assertContains('-f', $raw);
        self::assertContains('rawvideo', $raw);
        self::assertContains('gray', $raw);
        self::assertContains('120', $raw);

        $png = FfmpegPipelineBuilder::buildExtractFramesCommand('ffmpeg', 'in.mp4', 'frame_%04d.png', 'png', 'rgb24');
        self::assertNotContains('rawvideo', $png);
        self::assertContains('rgb24', $png);
    }

    public function testBuildsAudioExtractMuxConcatContactSceneAndReferenceCommands(): void
    {
        $audio = FfmpegPipelineBuilder::buildExtractAudioCommand('ffmpeg', 'in.mp4', 'out.wav', 'pcm_s16le', 48000, 1);
        self::assertContains('-vn', $audio);
        self::assertContains('pcm_s16le', $audio);

        $mux = FfmpegPipelineBuilder::buildMuxAudioCommand('ffmpeg', 'v.mp4', 'a.wav', 'out.mp4', 'copy', 'aac', 0.25, true);
        self::assertContains('-shortest', $mux);
        self::assertContains('0.250', $mux);

        $concat = FfmpegPipelineBuilder::buildConcatCommand('ffmpeg', 'list.txt', 'merged.mp4', true);
        self::assertContains('concat', $concat);
        self::assertContains('copy', $concat);

        $sheet = FfmpegPipelineBuilder::buildContactSheetCommand('ffmpeg', 'in.mp4', 'sheet.png', 4, 3, 320, 2.0);
        self::assertContains('fps=1/2.0000,scale=320:-1:flags=neighbor,tile=4x3', $sheet);

        $scene = FfmpegPipelineBuilder::buildSceneDetectCommand('ffmpeg', 'in.mp4', 0.4);
        self::assertContains("select='gt(scene,0.4000)',showinfo", $scene);

        $ssim = FfmpegPipelineBuilder::buildReferenceQualityCommand('ffmpeg', 'dist.mp4', 'ref.mp4', 'ssim');
        self::assertContains('ssim', $ssim);

        $combined = FfmpegPipelineBuilder::buildCombinedQualityProbeCommand('ffmpeg', 'in.mp4');
        self::assertContains('info', $combined);
        self::assertContains('signalstats,metadata=mode=print:key=lavfi.signalstats.YAVG', $combined);
        self::assertContains('framemd5', $combined);
    }

    public function testRejectsInvalidQualityMetric(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FfmpegPipelineBuilder::buildReferenceQualityCommand('ffmpeg', 'd.mp4', 'r.mp4', 'bogus');
    }
}

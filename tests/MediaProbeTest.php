<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Valgorithms\Rigmesh\Video\Probe\MediaInfo;
use Valgorithms\Rigmesh\Video\Probe\MediaProbe;

final class MediaProbeTest extends TestCase
{
    public function testParsesVideoWithAudioAndFractionalFps(): void
    {
        $json = (string) json_encode([
            'format' => [
                'format_name' => 'mov,mp4,m4a,3gp,3g2,mj2',
                'duration' => '12.500000',
                'size' => '1048576',
                'bit_rate' => '671088',
            ],
            'streams' => [
                [
                    'index' => 0,
                    'codec_type' => 'video',
                    'codec_name' => 'h264',
                    'width' => 1920,
                    'height' => 1080,
                    'pix_fmt' => 'yuv420p',
                    'avg_frame_rate' => '30000/1001',
                    'nb_frames' => '375',
                    'color_space' => 'bt709',
                    'side_data_list' => [['rotation' => -90]],
                ],
                [
                    'index' => 1,
                    'codec_type' => 'audio',
                    'codec_name' => 'aac',
                    'sample_rate' => '48000',
                    'channels' => 2,
                    'bit_rate' => '192000',
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $info = MediaProbe::parseFfprobeJson($json);
        self::assertSame(MediaInfo::SCHEMA, $info->toArray()['schema']);
        self::assertFalse($info->isStillImage);
        self::assertTrue($info->hasAudio());
        self::assertSame(12.5, $info->durationSeconds);

        $video = $info->primaryVideo();
        self::assertNotNull($video);
        self::assertSame('h264', $video->codecName);
        self::assertSame(1920, $video->width);
        self::assertSame(-90, $video->rotation);
        self::assertEqualsWithDelta(29.97003, $video->fps ?? 0.0, 0.001);

        $audio = $info->primaryAudio();
        self::assertNotNull($audio);
        self::assertSame(48000, $audio->sampleRate);
        self::assertSame(2, $audio->channels);
    }

    public function testDetectsStillImage(): void
    {
        $json = (string) json_encode([
            'format' => [
                'format_name' => 'png_pipe',
                'duration' => '0.0',
                'size' => '4096',
            ],
            'streams' => [
                [
                    'index' => 0,
                    'codec_type' => 'video',
                    'codec_name' => 'png',
                    'width' => 640,
                    'height' => 480,
                    'pix_fmt' => 'rgb24',
                    'nb_frames' => '1',
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $info = MediaProbe::parseFfprobeJson($json);
        self::assertTrue($info->isStillImage);
        self::assertFalse($info->hasAudio());
    }

    public function testParsesAndDeduplicatesKeyframeTimestamps(): void
    {
        $stdout = "4.000,\n0.000\r\n2.000\n2.000000\n-1.0\ninvalid\n6.500\n";
        $kfs = MediaProbe::parseKeyframeTimestamps($stdout);
        self::assertSame([0.0, 2.0, 4.0, 6.5], $kfs);
    }

    public function testRejectsInvalidJson(): void
    {
        $this->expectException(RuntimeException::class);
        MediaProbe::parseFfprobeJson('{not json');
    }

    public function testBuildsShellFreeProbeCommands(): void
    {
        self::assertSame(
            ['ffprobe', '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', 'clip.mp4'],
            MediaProbe::buildProbeCommand('ffprobe', 'clip.mp4'),
        );
        self::assertSame(
            ['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-skip_frame', 'nokey', '-show_entries', 'frame=pts_time', '-of', 'csv=p=0', 'clip.mp4'],
            MediaProbe::buildKeyframeProbeCommand('ffprobe', 'clip.mp4'),
        );
    }
}

<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Valgorithms\Rigmesh\Video\Analysis\AnalyzerRegistry;
use Valgorithms\Rigmesh\Video\Analysis\FrameQualityAnalyzer;
use Valgorithms\Rigmesh\Video\Analysis\OpticalVibrationAnalyzer;
use Valgorithms\Rigmesh\Video\Analysis\SceneCutAnalyzer;
use Valgorithms\Rigmesh\Video\Policy\VideoPolicy;

final class AnalyzersTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
        $this->tempDirs = [];
    }

    public function testSceneCutAnalyzerParsesShowinfo(): void
    {
        $stderr = "[Parsed_showinfo_1] n:   4 pts:  4000 pts_time:2.500\n[Parsed_showinfo_1] n:  12 pts: 12000 pts_time:7.250\n";
        $analyzer = new SceneCutAnalyzer('ffmpeg', static fn (array $argv): array => [
            'exit_code' => 0,
            'stdout' => '',
            'stderr' => $stderr,
        ]);

        $res = $analyzer->analyze('clip.mp4', ['threshold' => 0.3], VideoPolicy::default());
        self::assertTrue($res->passed);
        self::assertSame(2, $res->metrics['cut_count']);
        self::assertSame(2.5, $res->events[0]['pts_time']);
    }

    public function testFrameQualityAnalyzerEvaluatesContinuityFlashAndReferenceMetrics(): void
    {
        $md5 = implode("\n", array_map(static fn (int $i): string => "0, {$i}, {$i}, 1, 10, h{$i}", range(0, 24)));
        $luma = implode("\n", array_fill(0, 25, '[Parsed_metadata_1 @ 0x1] lavfi.signalstats.YAVG=100.0'));
        $calls = 0;

        $analyzer = new FrameQualityAnalyzer('ffmpeg', static function (array $argv) use ($md5, $luma, &$calls): array {
            $calls++;
            if (in_array('framemd5', $argv, true) && in_array('signalstats,metadata=mode=print:key=lavfi.signalstats.YAVG', $argv, true)) {
                return ['exit_code' => 0, 'stdout' => $md5, 'stderr' => $luma];
            }
            if (in_array('ssim', $argv, true)) {
                return ['exit_code' => 0, 'stdout' => '', 'stderr' => '[Parsed_ssim_0] SSIM Y:0.99 All:0.985412 (18.36)'];
            }
            if (in_array('psnr', $argv, true)) {
                return ['exit_code' => 0, 'stdout' => '', 'stderr' => '[Parsed_psnr_0] PSNR y:43.0 average:42.150000 min:40.0'];
            }

            return ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        $res = $analyzer->analyze('dist.mp4', ['capture_fps' => 25.0, 'reference_path' => 'ref.mp4'], VideoPolicy::default());
        self::assertTrue($res->passed);
        self::assertSame(3, $calls);
        self::assertSame(25.0, $res->metrics['effective_unique_fps']);
        self::assertEqualsWithDelta(0.985412, $res->metrics['ssim_all'], 0.0001);
        self::assertEqualsWithDelta(42.15, $res->metrics['psnr_average_db'], 0.001);
        self::assertSame([42.5, 190.25], FrameQualityAnalyzer::parseSignalstatsYavg("lavfi.signalstats.YAVG=42.5\r\n[Parsed_metadata_1 @ 0x1] lavfi.signalstats.YAVG=190.25\r\n"));
    }

    public function testOpticalVibrationAnalyzerDeniedByDefaultAndRunsRealPythonWhenOptedIn(): void
    {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-opt-' . bin2hex(random_bytes(5));
        mkdir($tmp, 0700, true);
        $this->tempDirs[] = $tmp;

        $width = 16;
        $height = 256;
        $rowRate = 8000.0;
        $freqHz = 400.0;
        $pgm = "P5\n{$width} {$height}\n255\n";
        for ($y = 0; $y < $height; $y++) {
            $val = max(0, min(255, (int) round(128.0 + 40.0 * sin(2.0 * M_PI * $freqHz * $y / $rowRate))));
            $pgm .= str_repeat(chr($val), $width);
        }
        $pgmPath = $tmp . DIRECTORY_SEPARATOR . 'sample.pgm';
        file_put_contents($pgmPath, $pgm);

        $registry = new AnalyzerRegistry();
        $registry->register(new OpticalVibrationAnalyzer());

        // Denied by default policy.
        try {
            $registry->run('optical_vibration', 'sample.pgm', [], VideoPolicy::jailed($tmp, false));
            self::fail('Expected default policy to block forensic optical_vibration analyzer.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Forensic analyzer', $e->getMessage());
        }

        // Allowed when explicitly opted in; executes the real zero-dep Python analyzer.
        if (!OpticalVibrationAnalyzer::isPython3Available()) {
            self::markTestSkipped('Python 3 runtime unavailable on this host (untested).');
        }
        $res = $registry->run(
            'optical_vibration',
            'sample.pgm',
            ['mode' => 'rolling_shutter', 'row_rate_hz' => $rowRate, 'wav_out' => 'recovered.wav'],
            VideoPolicy::jailed($tmp, true),
        );

        self::assertTrue($res->passed);
        self::assertSame('optical_vibration', $res->analyzerId);
        self::assertEqualsWithDelta($freqHz, (float) ($res->metrics['dominant_frequency_hz'] ?? 0.0), 35.0);
        self::assertFileExists($tmp . DIRECTORY_SEPARATOR . 'recovered.wav');
        self::assertNotEmpty($res->warnings);
    }
}

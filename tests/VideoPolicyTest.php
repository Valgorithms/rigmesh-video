<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;
use Valgorithms\Rigmesh\Video\Policy\VideoPolicy;

final class VideoPolicyTest extends TestCase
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

    public function testDefaultPolicyDeniesForensicAndRedactsSanitizedRoot(): void
    {
        $policy = VideoPolicy::default();
        self::assertFalse($policy->allowForensicAnalysis);
        self::assertFalse($policy->allowRemoteProcessing);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Forensic analyzer');
        $policy->assertAnalyzerAllowed('optical_vibration', true);
    }

    public function testOptInAllowsForensicAnalyzerAndNonForensicAlwaysAllowed(): void
    {
        $default = VideoPolicy::default();
        $default->assertAnalyzerAllowed('scene_cut', false);

        $optIn = new VideoPolicy(allowForensicAnalysis: true);
        $optIn->assertAnalyzerAllowed('optical_vibration', true);
        self::assertTrue($optIn->allowForensicAnalysis);
    }

    public function testJailedPolicyEnforcesPathConfinementAndRedactsRoot(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-vid-pol-' . bin2hex(random_bytes(5));
        mkdir($root, 0700, true);
        $this->tempDirs[] = $root;
        $sample = $root . DIRECTORY_SEPARATOR . 'clip.mp4';
        file_put_contents($sample, 'stub');

        $policy = VideoPolicy::jailed($root);
        $resolved = $policy->resolveInputPath('clip.mp4', true);
        self::assertSame(realpath($sample), $resolved);

        $sanitized = $policy->toSanitizedArray();
        self::assertTrue($sanitized['jailed']);
        self::assertSame(PrivacySanitizer::REDACTED, $sanitized['allowed_root_dir']);

        $this->expectException(InvalidArgumentException::class);
        $policy->resolveInputPath('../outside.mp4', false);
    }

    public function testUnjailedPolicyRejectsTraversalAndControlBytes(): void
    {
        $policy = VideoPolicy::default();

        $this->expectException(InvalidArgumentException::class);
        $policy->resolveInputPath('foo/../bar.mp4', false);
    }

    public function testDimensionAndRawFrameAndBitrateCaps(): void
    {
        $policy = new VideoPolicy(
            allowRawFrameExport: true,
            maxRawFrames: 10,
            maxWidth: 1920,
            maxHeight: 1080,
            maxBitrateKbps: 20_000,
            maxDurationSeconds: 60.0,
        );

        $policy->assertDimensionsAllowed(1920, 1080);
        $policy->assertRawFrameCountAllowed(10);
        $policy->assertBitrateAllowed(20_000);
        $policy->assertDurationAllowed(60.0);

        $this->expectException(RuntimeException::class);
        $policy->assertRawFrameCountAllowed(11);
    }

    public function testDimensionCapRejectsOversizedWidth(): void
    {
        $policy = new VideoPolicy(maxWidth: 1280, maxHeight: 720);

        $this->expectException(RuntimeException::class);
        $policy->assertDimensionsAllowed(1920, 720);
    }
}

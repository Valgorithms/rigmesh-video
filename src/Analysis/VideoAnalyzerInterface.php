<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Analysis;

use Valgorithms\Rigmesh\Video\Policy\VideoPolicy;

/**
 * Contract for pluggable video and still-image analyzers (deterministic or ML/forensic workers).
 */
interface VideoAnalyzerInterface
{
    public function id(): string;

    /**
     * Forensic/side-channel analyzers (e.g., acoustic vibration extraction from silent video or
     * rolling-shutter images) are denied unless VideoPolicy::$allowForensicAnalysis is true.
     */
    public function isForensic(): bool;

    public function supportsStillImages(): bool;

    /**
     * @param array<string, mixed> $options
     */
    public function analyze(string $inputPath, array $options, VideoPolicy $policy): AnalysisResult;
}

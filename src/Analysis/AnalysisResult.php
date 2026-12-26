<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Analysis;

use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

/**
 * Normalized output of a VideoAnalyzerInterface run (`rigmesh.video.analysis.v1`).
 */
final readonly class AnalysisResult
{
    public const string SCHEMA = 'rigmesh.video.analysis.v1';

    /**
     * @param array<string, mixed> $metrics
     * @param list<array<string, mixed>> $events
     * @param list<array<string, mixed>> $artifacts
     * @param list<string> $warnings
     */
    public function __construct(
        public string $analyzerId,
        public string $kind,
        public bool $passed,
        public array $metrics = [],
        public array $events = [],
        public array $artifacts = [],
        public array $warnings = [],
        public string $provenance = 'measured',
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toSanitizedArray(): array
    {
        return PrivacySanitizer::sanitizeArray([
            'schema' => self::SCHEMA,
            'analyzer_id' => $this->analyzerId,
            'kind' => $this->kind,
            'passed' => $this->passed,
            'metrics' => $this->metrics,
            'events' => $this->events,
            'artifacts' => $this->artifacts,
            'warnings' => $this->warnings,
            'provenance' => $this->provenance,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Analysis;

use InvalidArgumentException;
use RuntimeException;
use Valgorithms\Rigmesh\Video\Policy\VideoPolicy;

/**
 * Registry dispatching pluggable analyzers after enforcing VideoPolicy checks.
 */
final class AnalyzerRegistry
{
    /** @var array<string, VideoAnalyzerInterface> */
    private array $analyzers = [];

    public function register(VideoAnalyzerInterface $analyzer): void
    {
        $id = $analyzer->id();
        if (preg_match('/^[a-z0-9._-]{1,64}$/D', $id) !== 1) {
            throw new InvalidArgumentException("Invalid analyzer ID: '{$id}'.");
        }
        $this->analyzers[$id] = $analyzer;
    }

    public function get(string $id): ?VideoAnalyzerInterface
    {
        return $this->analyzers[$id] ?? null;
    }

    /**
     * @return list<array{id: string, forensic: bool, supports_still_images: bool}>
     */
    public function listMetadata(): array
    {
        $out = [];
        foreach ($this->analyzers as $analyzer) {
            $out[] = [
                'id' => $analyzer->id(),
                'forensic' => $analyzer->isForensic(),
                'supports_still_images' => $analyzer->supportsStillImages(),
            ];
        }

        return $out;
    }

    /**
     * Enforce policy (forensic opt-in + input path confinement) before invoking the analyzer.
     *
     * @param array<string, mixed> $options
     */
    public function run(string $id, string $inputPath, array $options, VideoPolicy $policy): AnalysisResult
    {
        $analyzer = $this->analyzers[$id] ?? null;
        if ($analyzer === null) {
            throw new RuntimeException("Unknown video analyzer: '{$id}'.");
        }

        $policy->assertAnalyzerAllowed($analyzer->id(), $analyzer->isForensic());
        $resolvedInput = $policy->resolveInputPath($inputPath, false);

        return $analyzer->analyze($resolvedInput, $options, $policy);
    }
}

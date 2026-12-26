<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Policy;

use InvalidArgumentException;
use RuntimeException;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;
use Valgorithms\Rigmesh\Storage\PathConfinement;

/**
 * Default-closed security, resource, and privacy policy for video/still-image pipelines.
 *
 * Forensic/side-channel analyzers (e.g., rolling-shutter optical vibration recovery) are
 * disabled unless explicitly opted in with `$allowForensicAnalysis = true`.
 */
final readonly class VideoPolicy
{
    public function __construct(
        public ?string $allowedRootDir = null,
        public bool $allowRemoteProcessing = false,
        public bool $allowRawFrameExport = true,
        public bool $allowForensicAnalysis = false,
        public int $maxRawFrames = 600,
        public int $maxWidth = 7680,
        public int $maxHeight = 4320,
        public float $maxDurationSeconds = 3600.0,
        public int $maxBitrateKbps = 100_000,
        public int $maxChunks = 256,
    ) {
        if ($this->allowedRootDir !== null) {
            if ($this->allowedRootDir === '' || str_contains($this->allowedRootDir, "\0")) {
                throw new InvalidArgumentException('allowedRootDir must be null or a non-empty path without NUL bytes.');
            }
            if (is_link($this->allowedRootDir)) {
                throw new RuntimeException('Refusing symlinked video policy root directory.');
            }
        }
        if ($this->maxRawFrames < 1) {
            throw new InvalidArgumentException('maxRawFrames must be >= 1.');
        }
        if ($this->maxWidth < 1 || $this->maxHeight < 1) {
            throw new InvalidArgumentException('maxWidth and maxHeight must be >= 1.');
        }
        if (!is_finite($this->maxDurationSeconds) || $this->maxDurationSeconds <= 0.0) {
            throw new InvalidArgumentException('maxDurationSeconds must be positive and finite.');
        }
        if ($this->maxBitrateKbps < 1) {
            throw new InvalidArgumentException('maxBitrateKbps must be >= 1.');
        }
        if ($this->maxChunks < 1) {
            throw new InvalidArgumentException('maxChunks must be >= 1.');
        }
    }

    public static function default(): self
    {
        return new self();
    }

    public static function jailed(string $rootDir, bool $allowForensicAnalysis = false): self
    {
        return new self(
            allowedRootDir: $rootDir,
            allowForensicAnalysis: $allowForensicAnalysis,
        );
    }

    public function resolveInputPath(string $path, bool $mustExist = false): string
    {
        if ($this->allowedRootDir !== null) {
            return PathConfinement::resolveWithinRoot($this->allowedRootDir, $path, $mustExist);
        }

        return self::validateUnjailedPath($path, $mustExist, true);
    }

    public function resolveOutputPath(string $path): string
    {
        if ($this->allowedRootDir !== null) {
            return PathConfinement::resolveWithinRoot($this->allowedRootDir, $path, false);
        }

        return self::validateUnjailedPath($path, false, true);
    }

    public function assertAnalyzerAllowed(string $analyzerId, bool $isForensic): void
    {
        if ($isForensic && !$this->allowForensicAnalysis) {
            throw new RuntimeException(
                "Forensic analyzer '{$analyzerId}' is disabled by default VideoPolicy (set allowForensicAnalysis=true to opt in).",
            );
        }
    }

    public function assertDimensionsAllowed(?int $width, ?int $height): void
    {
        if ($width !== null && ($width < 1 || $width > $this->maxWidth)) {
            throw new RuntimeException("Video width {$width} exceeds policy limit ({$this->maxWidth}).");
        }
        if ($height !== null && ($height < 1 || $height > $this->maxHeight)) {
            throw new RuntimeException("Video height {$height} exceeds policy limit ({$this->maxHeight}).");
        }
    }

    public function assertRawFrameCountAllowed(int $frames): void
    {
        if (!$this->allowRawFrameExport) {
            throw new RuntimeException('Raw frame export is disabled by host VideoPolicy.');
        }
        if ($frames < 1 || $frames > $this->maxRawFrames) {
            throw new RuntimeException("Requested raw frame count {$frames} exceeds policy limit ({$this->maxRawFrames}).");
        }
    }

    public function assertDurationAllowed(float $durationSeconds): void
    {
        if (!is_finite($durationSeconds) || $durationSeconds < 0.0) {
            throw new InvalidArgumentException('Duration must be finite and non-negative.');
        }
        if ($durationSeconds > $this->maxDurationSeconds) {
            throw new RuntimeException(
                sprintf('Duration %.2fs exceeds policy limit (%.2fs).', $durationSeconds, $this->maxDurationSeconds),
            );
        }
    }

    public function assertBitrateAllowed(?int $bitrateKbps): void
    {
        if ($bitrateKbps !== null && ($bitrateKbps < 1 || $bitrateKbps > $this->maxBitrateKbps)) {
            throw new RuntimeException("Bitrate {$bitrateKbps} kbps exceeds policy limit ({$this->maxBitrateKbps} kbps).");
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toSanitizedArray(): array
    {
        return [
            'jailed' => $this->allowedRootDir !== null,
            'allowed_root_dir' => $this->allowedRootDir !== null ? PrivacySanitizer::REDACTED : null,
            'allow_remote_processing' => $this->allowRemoteProcessing,
            'allow_raw_frame_export' => $this->allowRawFrameExport,
            'allow_forensic_analysis' => $this->allowForensicAnalysis,
            'max_raw_frames' => $this->maxRawFrames,
            'max_width' => $this->maxWidth,
            'max_height' => $this->maxHeight,
            'max_duration_seconds' => $this->maxDurationSeconds,
            'max_bitrate_kbps' => $this->maxBitrateKbps,
            'max_chunks' => $this->maxChunks,
        ];
    }

    private static function validateUnjailedPath(string $path, bool $mustExist, bool $rejectSymlink): string
    {
        if ($path === '' || trim($path) === '') {
            throw new InvalidArgumentException('Path must not be empty.');
        }
        if (str_contains($path, "\0") || preg_match('/[\x01-\x1F\x7F]/', $path) === 1) {
            throw new InvalidArgumentException('Path contains disallowed control characters.');
        }

        $normalized = str_replace('\\', '/', $path);
        $segments = explode('/', $normalized);
        foreach ($segments as $segment) {
            if ($segment === '..') {
                throw new InvalidArgumentException('Path must not contain parent traversal segments (..).');
            }
        }

        if ($rejectSymlink && is_link($path)) {
            throw new RuntimeException('Refusing symlink path in VideoPolicy.');
        }
        if ($mustExist && !is_file($path)) {
            throw new RuntimeException('Input media file does not exist.');
        }

        return $path;
    }
}

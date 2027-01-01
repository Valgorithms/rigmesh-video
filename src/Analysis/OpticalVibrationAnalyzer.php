<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Analysis;

use Closure;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Valgorithms\Rigmesh\Video\Policy\VideoPolicy;
use Valgorithms\Rigmesh\Video\Process\ProcessCapture;

/**
 * Opt-in forensic analyzer probing rolling-shutter row-scan or inter-frame luminance
 * vibration spectra via `python/rigmesh_video_analyzer.py`.
 *
 * Denied by default under VideoPolicy (`allowForensicAnalysis = false`).
 */
final class OpticalVibrationAnalyzer implements VideoAnalyzerInterface
{
    public const string ID = 'optical_vibration';

    /** @var list<string> */
    private readonly array $pythonCommand;

    private readonly string $scriptPath;

    /** @var Closure(list<string>): array{exit_code: int, stdout: string, stderr: string} */
    private readonly Closure $executor;

    /**
     * @param list<string>|null $pythonCommand
     * @param (callable(list<string>): array{exit_code: int, stdout: string, stderr: string})|null $executor
     */
    public function __construct(
        ?array $pythonCommand = null,
        ?string $scriptPath = null,
        ?callable $executor = null,
    ) {
        $this->pythonCommand = $pythonCommand ?? self::defaultPythonCommand();
        if ($this->pythonCommand === []) {
            throw new InvalidArgumentException('pythonCommand must not be empty.');
        }

        $this->scriptPath = $scriptPath ?? (dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'python' . DIRECTORY_SEPARATOR . 'rigmesh_video_analyzer.py');
        $this->executor = $executor !== null
            ? ($executor instanceof Closure ? $executor : Closure::fromCallable($executor))
            : static fn (array $argv): array => ProcessCapture::run($argv);
    }

    public function id(): string
    {
        return self::ID;
    }

    public function isForensic(): bool
    {
        return true;
    }

    public function supportsStillImages(): bool
    {
        return true;
    }

    public function analyze(string $inputPath, array $options, VideoPolicy $policy): AnalysisResult
    {
        $policy->assertAnalyzerAllowed(self::ID, true);

        $mode = isset($options['mode']) && is_string($options['mode']) ? $options['mode'] : 'rolling_shutter';
        $argv = [...$this->pythonCommand, $this->scriptPath];

        if ($mode === 'rolling_shutter') {
            $argv[] = 'analyze-rolling-shutter';
            $argv[] = '--input';
            $argv[] = $inputPath;
            if (isset($options['row_rate_hz'])) {
                $argv[] = '--row-rate-hz';
                $argv[] = (string) (float) $options['row_rate_hz'];
            }
        } elseif ($mode === 'frame_vibration') {
            $argv[] = 'analyze-frame-vibration';
            $argv[] = '--input';
            $argv[] = $inputPath;
            foreach (['width', 'height', 'channels'] as $dim) {
                if (!isset($options[$dim])) {
                    throw new InvalidArgumentException("frame_vibration mode requires '{$dim}'.");
                }
            }
            $width = (int) $options['width'];
            $height = (int) $options['height'];
            $policy->assertDimensionsAllowed($width, $height);
            $argv[] = '--width';
            $argv[] = (string) $width;
            $argv[] = '--height';
            $argv[] = (string) $height;
            $argv[] = '--channels';
            $argv[] = (string) (int) $options['channels'];
            if (isset($options['fps'])) {
                $argv[] = '--fps';
                $argv[] = (string) (float) $options['fps'];
            }
        } else {
            throw new InvalidArgumentException("Unsupported optical vibration mode: '{$mode}'.");
        }

        $topPeaks = isset($options['top_peaks']) ? max(1, (int) $options['top_peaks']) : 5;
        $argv[] = '--top-peaks';
        $argv[] = (string) $topPeaks;

        if (isset($options['wav_out']) && is_string($options['wav_out']) && $options['wav_out'] !== '') {
            $resolvedWav = $policy->resolveOutputPath($options['wav_out']);
            $argv[] = '--wav-out';
            $argv[] = $resolvedWav;
        }

        $res = ($this->executor)($argv);
        if (($res['exit_code'] ?? 1) !== 0) {
            throw new RuntimeException('Optical vibration analyzer failed: ' . trim((string) ($res['stderr'] ?? '')));
        }

        try {
            $payload = json_decode((string) ($res['stdout'] ?? ''), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid JSON returned by optical vibration analyzer: ' . $e->getMessage(), 0, $e);
        }

        if (!is_array($payload)) {
            throw new RuntimeException('Optical vibration analyzer JSON root must be an object.');
        }

        $peaks = isset($payload['peaks']) && is_array($payload['peaks']) ? array_values($payload['peaks']) : [];
        $artifacts = [];
        if (isset($payload['wav_out']) && is_string($payload['wav_out']) && $payload['wav_out'] !== '') {
            $artifacts[] = [
                'kind' => 'experimental_vibration_wav',
                'path' => basename($payload['wav_out']),
                'sample_rate_hz' => $payload['sample_rate_hz'] ?? null,
            ];
        }

        $warnings = [];
        if (isset($payload['experimental_note']) && is_string($payload['experimental_note']) && $payload['experimental_note'] !== '') {
            $warnings[] = $payload['experimental_note'];
        }

        unset($payload['peaks'], $payload['experimental_note'], $payload['wav_out']);

        return new AnalysisResult(
            analyzerId: self::ID,
            kind: $mode,
            passed: true,
            metrics: $payload,
            events: $peaks,
            artifacts: $artifacts,
            warnings: $warnings,
            provenance: isset($payload['provenance']) && is_string($payload['provenance']) ? $payload['provenance'] : 'measured',
        );
    }

    /**
     * Resolve a working Python 3 executable without invoking `-3` through PHP proc_open
     * (`bypass_shell => true` quotes `"-3"`, which Windows `py.exe` forwards to `python.exe`).
     *
     * @return list<string>
     */
    public static function defaultPythonCommand(): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return ['python3'];
        }

        foreach ([['py'], ['python3'], ['python']] as $candidate) {
            try {
                $res = ProcessCapture::run([...$candidate, '-c', 'import sys; raise SystemExit(0 if sys.version_info[0] >= 3 else 1)']);
                if ($res['exit_code'] === 0) {
                    return $candidate;
                }
            } catch (RuntimeException) {
                continue;
            }
        }

        return ['py'];
    }

    /**
     * Verify that a functional Python 3 interpreter is actually runnable (guards against
     * Windows Store python3.exe stubs and py.exe launchers with no installed runtime).
     *
     * @param list<string>|null $pythonCommand
     */
    public static function isPython3Available(?array $pythonCommand = null): bool
    {
        $cmd = $pythonCommand ?? self::defaultPythonCommand();
        if ($cmd === []) {
            return false;
        }
        try {
            $res = ProcessCapture::run([...$cmd, '-c', 'import sys; raise SystemExit(0 if sys.version_info[0] >= 3 else 1)']);

            return $res['exit_code'] === 0;
        } catch (RuntimeException) {
            return false;
        }
    }
}

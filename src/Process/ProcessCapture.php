<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Process;

use InvalidArgumentException;
use RuntimeException;

/**
 * Cross-OS shell-free command execution using temporary stdout/stderr files
 * to avoid blocking anonymous pipes on Windows.
 */
final class ProcessCapture
{
    /**
     * Execute an argv array without a shell and return exit code, stdout, and stderr.
     *
     * @param list<string> $argv
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    public static function run(array $argv, ?string $cwd = null): array
    {
        if ($argv === []) {
            throw new InvalidArgumentException('Command argv must not be empty.');
        }
        foreach ($argv as $arg) {
            if (!is_string($arg) || $arg === '' || str_contains($arg, "\0")) {
                throw new InvalidArgumentException('Command argv entries must be non-empty strings without NUL bytes.');
            }
        }
        if ($cwd !== null && ($cwd === '' || str_contains($cwd, "\0"))) {
            throw new InvalidArgumentException('Command cwd must be null or a non-empty string without NUL bytes.');
        }

        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-video-' . bin2hex(random_bytes(6));
        if (!@mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
            throw new RuntimeException('Unable to create temporary process capture directory.');
        }

        $stdoutFile = $tmpDir . DIRECTORY_SEPARATOR . 'out.txt';
        $stderrFile = $tmpDir . DIRECTORY_SEPARATOR . 'err.txt';

        try {
            $pipes = [];
            $proc = @proc_open(
                $argv,
                [
                    0 => ['pipe', 'r'],
                    1 => ['file', $stdoutFile, 'wb'],
                    2 => ['file', $stderrFile, 'wb'],
                ],
                $pipes,
                $cwd,
                null,
                ['bypass_shell' => true],
            );
            if (!is_resource($proc)) {
                throw new RuntimeException('Failed to execute command: ' . basename($argv[0]));
            }
            if (isset($pipes[0]) && is_resource($pipes[0])) {
                fclose($pipes[0]);
            }

            $exitCode = proc_close($proc);
            $stdout = is_file($stdoutFile) ? (string) file_get_contents($stdoutFile) : '';
            $stderr = is_file($stderrFile) ? (string) file_get_contents($stderrFile) : '';

            return [
                'exit_code' => $exitCode,
                'stdout' => $stdout,
                'stderr' => $stderr,
            ];
        } finally {
            @unlink($stdoutFile);
            @unlink($stderrFile);
            @rmdir($tmpDir);
        }
    }

    /**
     * Execute an argv array without a shell, returning stdout or throwing on non-zero exit.
     *
     * @param list<string> $argv
     */
    public static function runOrFail(array $argv, ?string $cwd = null): string
    {
        $result = self::run($argv, $cwd);
        if ($result['exit_code'] !== 0) {
            $detail = trim($result['stderr']);
            throw new RuntimeException(
                sprintf('Command %s failed (exit %d)%s', basename($argv[0]), $result['exit_code'], $detail !== '' ? ": {$detail}" : '.'),
            );
        }

        return $result['stdout'];
    }
}

<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use Throwable;
use Valgorithms\Rigmesh\Jobs\JobDispatcher;
use Valgorithms\Rigmesh\Jobs\JobManager;
use Valgorithms\Rigmesh\Jobs\RunnerRegistry;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Video\Job\VideoJobRunner;
use Valgorithms\Rigmesh\Video\Policy\VideoPolicy;

final class VideoJobRunnerTest extends TestCase
{
    public function testExecutesAllVideoWorkloadsAndBlocksForensicByDefault(): void
    {
        $loop = new StreamSelectLoop();
        $jobs = new JobManager();
        $registry = new RunnerRegistry();

        $probeJson = (string) json_encode([
            'format' => ['format_name' => 'mp4', 'duration' => '20.0'],
            'streams' => [
                ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264', 'width' => 1280, 'height' => 720],
            ],
        ], JSON_THROW_ON_ERROR);

        VideoJobRunner::registerAll(
            registry: $registry,
            ffmpegBin: 'ffmpeg',
            ffprobeBin: 'ffprobe',
            policy: VideoPolicy::default(),
            osEnv: OsEnvironment::Windows,
            executor: static function (array $argv) use ($probeJson): array {
                if ($argv[0] === 'ffprobe') {
                    return ['exit_code' => 0, 'stdout' => $probeJson, 'stderr' => ''];
                }
                if (in_array('-encoders', $argv, true)) {
                    return ['exit_code' => 0, 'stdout' => ' V....D libx264\n A....D libopus\n', 'stderr' => ''];
                }
                if (in_array('-decoders', $argv, true)) {
                    return ['exit_code' => 0, 'stdout' => ' V....D h264\n', 'stderr' => ''];
                }
                if (in_array('-hwaccels', $argv, true)) {
                    return ['exit_code' => 0, 'stdout' => "cuda\n", 'stderr' => ''];
                }
                if (in_array('-filters', $argv, true)) {
                    return ['exit_code' => 0, 'stdout' => " showinfo\n", 'stderr' => ''];
                }

                return ['exit_code' => 0, 'stdout' => '', 'stderr' => '[Parsed_showinfo_1] n: 5 pts_time:3.5'];
            },
        );

        $dispatcher = new JobDispatcher($jobs, $registry, $loop, localPeerId: 'local', maxConcurrency: 2);
        $dispatcher->start();

        $workloads = [
            ['video.probe', ['input_path' => 'clip.mp4']],
            ['video.codecs', []],
            ['video.transcode', ['input_path' => 'clip.mp4', 'output_path' => 'out.mp4', 'spec' => ['video_codec' => 'libx264']]],
            ['video.chunk_plan', ['total_duration_seconds' => 25.0, 'chunk_seconds' => 10.0, 'peer_ids' => ['p1', 'p2']]],
            ['video.extract_frames', ['input_path' => 'clip.mp4', 'output_path' => 'frames.raw', 'mode' => 'rawvideo', 'max_frames' => 10]],
            ['video.extract_audio', ['input_path' => 'clip.mp4', 'output_path' => 'audio.wav']],
            ['video.mux_audio', ['video_input_path' => 'clip.mp4', 'audio_input_path' => 'audio.wav', 'output_path' => 'mux.mp4']],
            ['video.concat', ['concat_list_file' => 'list.txt', 'output_path' => 'merged.mp4']],
            ['video.contact_sheet', ['input_path' => 'clip.mp4', 'output_path' => 'sheet.png']],
            ['video.analyze', ['analyzer' => 'scene_cut', 'input_path' => 'clip.mp4']],
        ];

        $ids = [];
        foreach ($workloads as $idx => [$wl, $params]) {
            $id = "vid_job_{$idx}";
            $jobs->submit($wl, $params, jobId: $id);
            $ids[] = $id;
        }
        $jobs->submit('video.analyze', ['analyzer' => 'optical_vibration', 'input_path' => 'clip.pgm'], jobId: 'vid_forensic_blocked');

        $tick = 0;
        $timer = $loop->addPeriodicTimer(0.01, static function () use ($jobs, $ids, $loop, &$tick): void {
            $tick++;
            $allIds = [...$ids, 'vid_forensic_blocked'];
            $done = true;
            foreach ($allIds as $id) {
                $status = $jobs->status($id);
                if ($status === null || !JobManager::isTerminalState((string) $status['state'])) {
                    $done = false;
                    break;
                }
            }
            if ($done || $tick > 200) {
                $loop->stop();
            }
        });
        $loop->run();
        $loop->cancelTimer($timer);

        foreach ($ids as $id) {
            $status = $jobs->status($id);
            self::assertSame(JobManager::STATE_SUCCEEDED, $status['state'] ?? null, "Job {$id} failed: " . json_encode($status));
            $artifacts = $jobs->artifacts($id);
            self::assertNotEmpty($artifacts['artifacts'] ?? [], "Job {$id} missing artifact.");
        }

        $blocked = $jobs->status('vid_forensic_blocked');
        self::assertSame(JobManager::STATE_FAILED, $blocked['state'] ?? null);
    }
}

<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Probe;

use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

/**
 * Host ffmpeg codec, hardware acceleration, and filter capability snapshot (`rigmesh.video.codecs.v1`).
 *
 * Always keeps `runtimeProvenance` as `untested` until real hardware encoding is benchmarked.
 */
final readonly class CodecCapabilityReport
{
    public const string SCHEMA = 'rigmesh.video.codecs.v1';

    /**
     * @param list<string> $videoEncoders
     * @param list<string> $videoDecoders
     * @param list<string> $audioEncoders
     * @param list<string> $hwAccels
     * @param list<string> $filters
     */
    public function __construct(
        public string $osEnv,
        public bool $ffmpegAvailable,
        public array $videoEncoders,
        public array $videoDecoders,
        public array $audioEncoders,
        public array $hwAccels,
        public array $filters,
        public string $runtimeProvenance = Provenance::Untested->value,
    ) {
    }

    public function supportsVideoEncoder(string $name): bool
    {
        return in_array($name, $this->videoEncoders, true);
    }

    public function supportsAudioEncoder(string $name): bool
    {
        return in_array($name, $this->audioEncoders, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'os_env' => $this->osEnv,
            'ffmpeg_available' => $this->ffmpegAvailable,
            'video_encoders' => $this->videoEncoders,
            'video_decoders' => $this->videoDecoders,
            'audio_encoders' => $this->audioEncoders,
            'hw_accels' => $this->hwAccels,
            'filters' => $this->filters,
            'runtime_provenance' => $this->runtimeProvenance,
        ];
    }
}

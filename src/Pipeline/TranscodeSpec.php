<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Video\Pipeline;

use InvalidArgumentException;

/**
 * Validated transcode/edit specification (`rigmesh.video.transcode.v1`).
 */
final readonly class TranscodeSpec
{
    public const string SCHEMA = 'rigmesh.video.transcode.v1';

    /** @var list<string> */
    public const array VIDEO_CODECS = [
        'copy',
        'libx264',
        'libx265',
        'libsvtav1',
        'libvpx-vp9',
        'ffv1',
        'prores_ks',
        'h264_nvenc',
        'hevc_nvenc',
        'av1_nvenc',
        'h264_amf',
        'hevc_amf',
        'h264_qsv',
        'hevc_qsv',
        'h264_vaapi',
        'hevc_vaapi',
        'h264_videotoolbox',
        'hevc_videotoolbox',
    ];

    /** @var list<string> */
    public const array AUDIO_CODECS = [
        'none',
        'copy',
        'aac',
        'libopus',
        'opus',
        'flac',
        'pcm_s16le',
        'pcm_f32le',
    ];

    /** @var list<string> */
    public const array SCALE_ALGORITHMS = [
        'lanczos',
        'bicubic',
        'bilinear',
        'neighbor',
    ];

    /** @var list<string> */
    public const array HW_ACCELS = [
        'none',
        'cuda',
        'd3d11va',
        'qsv',
        'vaapi',
        'videotoolbox',
    ];

    /**
     * @param array{x: int, y: int, width: int, height: int}|null $crop
     */
    public function __construct(
        public string $videoCodec = 'libx264',
        public string $audioCodec = 'aac',
        public int $crf = 18,
        public string $preset = 'medium',
        public string $pixelFormat = 'yuv420p',
        public ?int $width = null,
        public ?int $height = null,
        public string $scaleAlgorithm = 'lanczos',
        public ?array $crop = null,
        public ?float $fps = null,
        public ?float $speedFactor = null,
        public ?float $startSeconds = null,
        public ?float $durationSeconds = null,
        public string $hwAccel = 'none',
        public ?int $videoBitrateKbps = null,
        public int $audioBitrateKbps = 192,
    ) {
        if (!in_array($this->videoCodec, self::VIDEO_CODECS, true)) {
            throw new InvalidArgumentException("Unsupported video codec: '{$this->videoCodec}'.");
        }
        if (!in_array($this->audioCodec, self::AUDIO_CODECS, true)) {
            throw new InvalidArgumentException("Unsupported audio codec: '{$this->audioCodec}'.");
        }
        if (!in_array($this->scaleAlgorithm, self::SCALE_ALGORITHMS, true)) {
            throw new InvalidArgumentException("Unsupported scale algorithm: '{$this->scaleAlgorithm}'.");
        }
        if (!in_array($this->hwAccel, self::HW_ACCELS, true)) {
            throw new InvalidArgumentException("Unsupported hwAccel: '{$this->hwAccel}'.");
        }
        if ($this->crf < 0 || $this->crf > 63) {
            throw new InvalidArgumentException('crf must be between 0 and 63.');
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,24}$/D', $this->preset) !== 1) {
            throw new InvalidArgumentException("Invalid encoder preset: '{$this->preset}'.");
        }
        if (preg_match('/^[A-Za-z0-9_]{3,24}$/D', $this->pixelFormat) !== 1) {
            throw new InvalidArgumentException("Invalid pixel format: '{$this->pixelFormat}'.");
        }
        if (($this->width === null) !== ($this->height === null)) {
            throw new InvalidArgumentException('width and height must both be set or both be null.');
        }
        if ($this->width !== null && ($this->width < 2 || $this->height < 2)) {
            throw new InvalidArgumentException('width and height must be >= 2.');
        }
        if ($this->crop !== null) {
            foreach (['x', 'y', 'width', 'height'] as $k) {
                if (!isset($this->crop[$k]) || !is_int($this->crop[$k])) {
                    throw new InvalidArgumentException("crop requires integer '{$k}'.");
                }
            }
            if ($this->crop['x'] < 0 || $this->crop['y'] < 0 || $this->crop['width'] < 2 || $this->crop['height'] < 2) {
                throw new InvalidArgumentException('crop coordinates must be non-negative and dimensions >= 2.');
            }
        }
        if ($this->fps !== null && (!is_finite($this->fps) || $this->fps <= 0.0 || $this->fps > 240.0)) {
            throw new InvalidArgumentException('fps must be between 0 (exclusive) and 240.');
        }
        if ($this->speedFactor !== null && (!is_finite($this->speedFactor) || $this->speedFactor <= 0.0 || $this->speedFactor > 16.0)) {
            throw new InvalidArgumentException('speedFactor must be between 0 (exclusive) and 16.');
        }
        if ($this->startSeconds !== null && (!is_finite($this->startSeconds) || $this->startSeconds < 0.0)) {
            throw new InvalidArgumentException('startSeconds must be finite and >= 0.');
        }
        if ($this->durationSeconds !== null && (!is_finite($this->durationSeconds) || $this->durationSeconds <= 0.0)) {
            throw new InvalidArgumentException('durationSeconds must be finite and > 0.');
        }
        if ($this->videoBitrateKbps !== null && $this->videoBitrateKbps < 1) {
            throw new InvalidArgumentException('videoBitrateKbps must be >= 1.');
        }
        if ($this->audioBitrateKbps < 8 || $this->audioBitrateKbps > 2048) {
            throw new InvalidArgumentException('audioBitrateKbps must be between 8 and 2048.');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $crop = null;
        if (isset($data['crop']) && is_array($data['crop'])) {
            $crop = [
                'x' => (int) ($data['crop']['x'] ?? 0),
                'y' => (int) ($data['crop']['y'] ?? 0),
                'width' => (int) ($data['crop']['width'] ?? 0),
                'height' => (int) ($data['crop']['height'] ?? 0),
            ];
        }

        return new self(
            videoCodec: isset($data['video_codec']) && is_string($data['video_codec']) ? $data['video_codec'] : 'libx264',
            audioCodec: isset($data['audio_codec']) && is_string($data['audio_codec']) ? $data['audio_codec'] : 'aac',
            crf: isset($data['crf']) ? (int) $data['crf'] : 18,
            preset: isset($data['preset']) && is_string($data['preset']) ? $data['preset'] : 'medium',
            pixelFormat: isset($data['pixel_format']) && is_string($data['pixel_format']) ? $data['pixel_format'] : 'yuv420p',
            width: isset($data['width']) ? (int) $data['width'] : null,
            height: isset($data['height']) ? (int) $data['height'] : null,
            scaleAlgorithm: isset($data['scale_algorithm']) && is_string($data['scale_algorithm']) ? $data['scale_algorithm'] : 'lanczos',
            crop: $crop,
            fps: isset($data['fps']) ? (float) $data['fps'] : null,
            speedFactor: isset($data['speed_factor']) ? (float) $data['speed_factor'] : null,
            startSeconds: isset($data['start_seconds']) ? (float) $data['start_seconds'] : null,
            durationSeconds: isset($data['duration_seconds']) ? (float) $data['duration_seconds'] : null,
            hwAccel: isset($data['hw_accel']) && is_string($data['hw_accel']) ? $data['hw_accel'] : 'none',
            videoBitrateKbps: isset($data['video_bitrate_kbps']) ? (int) $data['video_bitrate_kbps'] : null,
            audioBitrateKbps: isset($data['audio_bitrate_kbps']) ? (int) $data['audio_bitrate_kbps'] : 192,
        );
    }

    public function hasVideoFilters(): bool
    {
        return $this->crop !== null
            || ($this->width !== null && $this->height !== null)
            || $this->speedFactor !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'video_codec' => $this->videoCodec,
            'audio_codec' => $this->audioCodec,
            'crf' => $this->crf,
            'preset' => $this->preset,
            'pixel_format' => $this->pixelFormat,
            'width' => $this->width,
            'height' => $this->height,
            'scale_algorithm' => $this->scaleAlgorithm,
            'crop' => $this->crop,
            'fps' => $this->fps,
            'speed_factor' => $this->speedFactor,
            'start_seconds' => $this->startSeconds,
            'duration_seconds' => $this->durationSeconds,
            'hw_accel' => $this->hwAccel,
            'video_bitrate_kbps' => $this->videoBitrateKbps,
            'audio_bitrate_kbps' => $this->audioBitrateKbps,
        ];
    }
}

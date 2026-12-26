# rigmesh-video

OS-agnostic video and still-image processing, media probing, transcoding, GOP/keyframe-aligned distributed chunk planning, automated frame quality analysis, and pluggable analysis pipelines for **rigmesh** (PHP 8.6 + zero-dependency Python 3 analyzer).

## Components

- **`Policy\VideoPolicy`**: Default-closed policy enforcing optional root-directory path confinement (`rigmesh-storage`'s `PathConfinement`), symlink/traversal refusal, dimension/raw-frame/bitrate/chunk caps, and explicit opt-in (`allowForensicAnalysis = true`) for acoustic side-channel / forensic analyzers.
- **`Process\ProcessCapture`**: Cross-OS shell-free command execution (`bypass_shell => true`) using temporary stdout/stderr files to avoid blocking anonymous pipes on Windows.
- **`Probe\`**: `MediaProbe` (`ffprobe` stream/format/still-image/keyframe JSON parsing into `MediaInfo`, `VideoStreamInfo`, `AudioStreamInfo`) and `CodecCapabilityProbe` (`ffmpeg` encoder/decoder/hwaccel/filter discovery into `CodecCapabilityReport`, always marking live GPU codec probing as `runtime_provenance: untested` until benchmarked on physical hardware).
- **`Pipeline\`**: `TranscodeSpec` (`rigmesh.video.transcode.v1`), `ChunkPlanner` (`rigmesh.video.chunk_plan.v1`, fixed-duration and keyframe-aligned GOP chunking with concat escaping), and shell-free `FfmpegPipelineBuilder` (transcode, lossless PNG/TIFF/rawvideo frame extraction, audio demux/mux, concat, contact sheets, scene detect, `framemd5`, `signalstats`, SSIM/PSNR).
- **`Analysis\`**: Pluggable `VideoAnalyzerInterface`, policy-enforcing `AnalyzerRegistry`, `SceneCutAnalyzer`, `FrameQualityAnalyzer` (unique FPS, duplicate holds, flash rate, SSIM/PSNR), and opt-in forensic `OpticalVibrationAnalyzer` (delegates to `python/rigmesh_video_analyzer.py`).
- **`Job\VideoJobRunner`**: `rigmesh-jobs` runner executing:
  - `video.probe`
  - `video.codecs`
  - `video.transcode`
  - `video.chunk_plan`
  - `video.extract_frames`
  - `video.extract_audio`
  - `video.mux_audio`
  - `video.concat`
  - `video.contact_sheet`
  - `video.analyze`
- **`python/rigmesh_video_analyzer.py`**: Zero-dependency Python 3 stdlib analyzer for uncompressed PGM (`P5`) / PPM (`P6`) and raw frame buffers (`analyze-rolling-shutter`, `analyze-frame-vibration`, `--selftest`), with optional 16-bit mono PCM `.wav` export compatible with `rigmesh-audio`.

## Security & Privacy Defaults

- **Default-closed forensic boundary:** `VideoPolicy::$allowForensicAnalysis` defaults to `false`. Running `optical_vibration` (or any custom analyzer with `isForensic() === true`) throws until explicitly opted in.
- **Path safety:** When `VideoPolicy::jailed($rootDir)` is used, every input/output path is confined via `PathConfinement::resolveWithinRoot()`. Even unjailed paths reject empty strings, NUL/control bytes, `..` traversal, and symlinks (`is_link`).
- **Sanitized output:** Policy and analysis summaries redact root directories and sensitive strings via `PrivacySanitizer`.

## Honest Provenance

- Offline PHPUnit tests, parser tests, command builders, policy enforcement, and synthetic PGM/raw-frame Python DSP tests are `measured` (synthetic inputs labeled `simulated`).
- Live GPU/hardware codec execution (NVENC/AMF/QSV/VAAPI/VideoToolbox) and real-world acoustic side-channel speech recovery from physical OIS cameras remain `untested` until run on real captures and hardware.
- WSL2 runs must always be labeled `wsl2`, never native Linux.

## Verification

```bash
composer install --no-interaction
composer test
python3 -m unittest discover -s python -v
```

On Windows, invoke `py -3 -m unittest discover -s python -v`.

## License

MIT — see [LICENSE](LICENSE).

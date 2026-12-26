"""Zero-dependency Python 3 optical/rolling-shutter vibration analyzer for rigmesh-video.

Supports uncompressed PGM (P5) / PPM (P6) still images and raw 8-bit grayscale/RGB
frame sequences. Emits JSON diagnostics and optional 16-bit mono PCM WAV output
compatible with rigmesh-audio.

Honest boundary: this module extracts raw luminance/row-scan vibration spectra only.
Intelligible speech recovery from real OIS smartphone photos or silent videos requires
un-reencoded sensor captures and dedicated ML models.
"""
from __future__ import annotations

import argparse
import json
import math
import os
import struct
import sys
import wave
from pathlib import Path
from typing import Any

EXPERIMENTAL_NOTE = (
    "Experimental side-channel vibration spectrum only. Speech reconstruction "
    "requires un-reencoded OIS/high-FPS captures and trained ML models."
)


def _assert_safe_path(raw: str, must_exist: bool) -> Path:
    if not raw or "\x00" in raw:
        raise ValueError("Path must be non-empty and must not contain NUL bytes.")
    path = Path(raw)
    if path.is_symlink():
        raise ValueError(f"Refusing symlink path: {raw}")
    if must_exist and not path.is_file():
        raise FileNotFoundError(f"Input file not found: {raw}")
    return path


def _read_pnm_tokens(data: bytes) -> tuple[str, int, int, int, int]:
    """Parse binary PGM (P5) or PPM (P6) header, returning (magic, width, height, maxval, offset)."""
    idx = 0
    tokens: list[bytes] = []
    n = len(data)
    while len(tokens) < 4 and idx < n:
        ch = data[idx : idx + 1]
        if ch in (b" ", b"\t", b"\r", b"\n"):
            idx += 1
            continue
        if ch == b"#":
            nl = data.find(b"\n", idx)
            if nl == -1:
                raise ValueError("Malformed PNM comment header.")
            idx = nl + 1
            continue
        start = idx
        while idx < n and data[idx : idx + 1] not in (b" ", b"\t", b"\r", b"\n", b"#"):
            idx += 1
        tokens.append(data[start:idx])

    if len(tokens) < 4:
        raise ValueError("Incomplete PNM header.")

    magic = tokens[0].decode("ascii", errors="strict")
    if magic not in ("P5", "P6"):
        raise ValueError(f"Unsupported PNM format '{magic}'; expected binary P5 (PGM) or P6 (PPM).")
    width = int(tokens[1])
    height = int(tokens[2])
    maxval = int(tokens[3])
    if width < 1 or height < 1 or maxval < 1 or maxval > 255:
        raise ValueError("PNM dimensions must be positive and maxval must be in 1..255.")

    if idx < n and data[idx : idx + 1] in (b" ", b"\t", b"\r", b"\n"):
        idx += 1
    return magic, width, height, maxval, idx


def load_pnm_row_means(path: Path) -> tuple[list[float], int, int]:
    """Load a binary PGM (P5) or PPM (P6) image and return mean luminance per row."""
    raw = path.read_bytes()
    magic, width, height, maxval, offset = _read_pnm_tokens(raw)
    channels = 1 if magic == "P5" else 3
    expected = width * height * channels
    pixels = raw[offset : offset + expected]
    if len(pixels) < expected:
        raise ValueError("Truncated PNM pixel payload.")

    scale = 255.0 / float(maxval)
    row_means: list[float] = []
    stride = width * channels
    for y in range(height):
        row = pixels[y * stride : (y + 1) * stride]
        if channels == 1:
            row_sum = float(sum(row))
            row_means.append((row_sum / width) * scale)
        else:
            luma_sum = 0.0
            for x in range(0, stride, 3):
                luma_sum += 0.299 * row[x] + 0.587 * row[x + 1] + 0.114 * row[x + 2]
            row_means.append((luma_sum / width) * scale)
    return row_means, width, height


def load_raw_frame_means(path: Path, width: int, height: int, channels: int) -> tuple[list[float], int]:
    """Compute per-frame mean luminance from a raw 8-bit grayscale/RGB frame sequence."""
    if width < 1 or height < 1 or channels not in (1, 3):
        raise ValueError("width/height must be positive and channels must be 1 or 3.")
    frame_bytes = width * height * channels
    raw = path.read_bytes()
    frame_count = len(raw) // frame_bytes
    if frame_count < 2:
        raise ValueError("Raw frame buffer must contain at least 2 complete frames.")

    means: list[float] = []
    pixels_per_frame = width * height
    for f in range(frame_count):
        chunk = raw[f * frame_bytes : (f + 1) * frame_bytes]
        if channels == 1:
            means.append(float(sum(chunk)) / pixels_per_frame)
        else:
            r_sum = sum(chunk[0::3])
            g_sum = sum(chunk[1::3])
            b_sum = sum(chunk[2::3])
            means.append((0.299 * r_sum + 0.587 * g_sum + 0.114 * b_sum) / pixels_per_frame)
    return means, frame_count


def _detrend_and_window(signal: list[float]) -> list[float]:
    n = len(signal)
    if n == 0:
        return []
    mean = sum(signal) / n
    centered = [x - mean for x in signal]
    if n == 1:
        return centered
    return [centered[i] * (0.5 - 0.5 * math.cos(2.0 * math.pi * i / (n - 1))) for i in range(n)]


def analyze_spectrum(signal: list[float], sample_rate_hz: float | None = None, top_peaks: int = 5) -> dict[str, Any]:
    """Run Hann-windowed DFT on a 1D luminance series and return top frequency peaks."""
    n = len(signal)
    if n < 4:
        raise ValueError("Signal must contain at least 4 samples.")
    if sample_rate_hz is not None and (not math.isfinite(sample_rate_hz) or sample_rate_hz <= 0.0):
        raise ValueError("sample_rate_hz must be finite and positive.")

    mean = sum(signal) / n
    centered = [x - mean for x in signal]
    rms = math.sqrt(sum(x * x for x in centered) / n)
    windowed = _detrend_and_window(signal)

    half = n // 2
    magnitudes: list[tuple[int, float]] = []
    for k in range(1, half + 1):
        re = 0.0
        im = 0.0
        angle_step = -2.0 * math.pi * k / n
        for t in range(n):
            angle = angle_step * t
            sample = windowed[t]
            re += sample * math.cos(angle)
            im += sample * math.sin(angle)
        mag = math.hypot(re, im) * (2.0 / n)
        magnitudes.append((k, mag))

    magnitudes.sort(key=lambda item: item[1], reverse=True)
    peaks: list[dict[str, float | int | None]] = []
    for bin_idx, mag in magnitudes[: max(1, top_peaks)]:
        norm_freq = bin_idx / n
        hz = norm_freq * sample_rate_hz if sample_rate_hz is not None else None
        peaks.append(
            {
                "bin": bin_idx,
                "normalized_freq": round(norm_freq, 6),
                "frequency_hz": round(hz, 3) if hz is not None else None,
                "magnitude": round(mag, 6),
            }
        )

    dominant = peaks[0] if peaks else None
    return {
        "sample_count": n,
        "dc_mean": round(mean, 6),
        "rms_ac": round(rms, 6),
        "sample_rate_hz": sample_rate_hz,
        "dominant_frequency_hz": dominant["frequency_hz"] if dominant else None,
        "dominant_normalized_freq": dominant["normalized_freq"] if dominant else None,
        "peaks": peaks,
    }


def write_pcm16_wav(signal: list[float], output_path: Path, sample_rate_hz: float) -> None:
    """Write a DC-removed, peak-normalized 16-bit mono PCM WAV file."""
    if not signal:
        raise ValueError("Cannot write empty signal to WAV.")
    rate = max(8000, min(192000, int(round(sample_rate_hz))))
    mean = sum(signal) / len(signal)
    centered = [x - mean for x in signal]
    peak = max((abs(x) for x in centered), default=0.0)
    scale = (0.9 * 32767.0 / peak) if peak > 1e-12 else 0.0

    output_path.parent.mkdir(parents=True, exist_ok=True)
    frames = bytearray()
    for sample in centered:
        val = max(-32767, min(32767, int(round(sample * scale))))
        frames.extend(struct.pack("<h", val))

    with wave.open(str(output_path), "wb") as wf:
        wf.setnchannels(1)
        wf.setsampwidth(2)
        wf.setframerate(rate)
        wf.writeframes(bytes(frames))


def build_synthetic_rolling_shutter_pgm(width: int = 32, height: int = 256, freq_hz: float = 400.0, row_rate_hz: float = 8000.0) -> bytes:
    """Generate a synthetic binary PGM (P5) image with a sinusoidal row vibration."""
    header = f"P5\n{width} {height}\n255\n".encode("ascii")
    body = bytearray(width * height)
    for y in range(height):
        val = int(round(128.0 + 40.0 * math.sin(2.0 * math.pi * freq_hz * y / row_rate_hz)))
        val = max(0, min(255, val))
        row_start = y * width
        body[row_start : row_start + width] = bytes([val]) * width
    return header + bytes(body)


def cmd_rolling_shutter(args: argparse.Namespace) -> dict[str, Any]:
    in_path = _assert_safe_path(args.input, must_exist=True)
    row_means, width, height = load_pnm_row_means(in_path)
    result = analyze_spectrum(row_means, sample_rate_hz=args.row_rate_hz, top_peaks=args.top_peaks)
    result.update(
        {
            "mode": "rolling_shutter",
            "width": width,
            "height": height,
            "provenance": "measured",
            "experimental_note": EXPERIMENTAL_NOTE,
        }
    )
    if args.wav_out:
        out_path = _assert_safe_path(args.wav_out, must_exist=False)
        rate = args.row_rate_hz if args.row_rate_hz is not None else 8000.0
        write_pcm16_wav(row_means, out_path, rate)
        result["wav_out"] = os.path.basename(str(out_path))
    return result


def cmd_frame_vibration(args: argparse.Namespace) -> dict[str, Any]:
    in_path = _assert_safe_path(args.input, must_exist=True)
    means, frame_count = load_raw_frame_means(in_path, args.width, args.height, args.channels)
    result = analyze_spectrum(means, sample_rate_hz=args.fps, top_peaks=args.top_peaks)
    result.update(
        {
            "mode": "frame_vibration",
            "width": args.width,
            "height": args.height,
            "channels": args.channels,
            "frame_count": frame_count,
            "provenance": "measured",
            "experimental_note": EXPERIMENTAL_NOTE,
        }
    )
    if args.wav_out:
        out_path = _assert_safe_path(args.wav_out, must_exist=False)
        rate = args.fps if args.fps is not None else 8000.0
        write_pcm16_wav(means, out_path, rate)
        result["wav_out"] = os.path.basename(str(out_path))
    return result


def cmd_selftest() -> dict[str, Any]:
    target_hz = 400.0
    row_rate = 8000.0
    height = 256
    row_means = [128.0 + 40.0 * math.sin(2.0 * math.pi * target_hz * y / row_rate) for y in range(height)]
    spectrum = analyze_spectrum(row_means, sample_rate_hz=row_rate, top_peaks=3)
    detected = spectrum["dominant_frequency_hz"]
    error_hz = abs(float(detected) - target_hz) if detected is not None else float("inf")
    passed = error_hz <= (row_rate / height)
    spectrum.update(
        {
            "mode": "selftest",
            "target_frequency_hz": target_hz,
            "error_hz": round(error_hz, 3),
            "passed": passed,
            "provenance": "simulated",
            "experimental_note": EXPERIMENTAL_NOTE,
        }
    )
    return spectrum


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(description="Zero-dependency optical vibration analyzer for rigmesh-video.")
    parser.add_argument("--selftest", action="store_true", help="Run synthetic sinusoidal rolling-shutter self-test.")
    sub = parser.add_subparsers(dest="command")

    rs = sub.add_parser("analyze-rolling-shutter", help="Analyze row-scan luminance vibration in a PGM/PPM image.")
    rs.add_argument("--input", required=True)
    rs.add_argument("--row-rate-hz", type=float, default=None)
    rs.add_argument("--top-peaks", type=int, default=5)
    rs.add_argument("--wav-out", default=None)

    fv = sub.add_parser("analyze-frame-vibration", help="Analyze temporal luminance vibration in a raw frame sequence.")
    fv.add_argument("--input", required=True)
    fv.add_argument("--width", type=int, required=True)
    fv.add_argument("--height", type=int, required=True)
    fv.add_argument("--channels", type=int, choices=[1, 3], default=1)
    fv.add_argument("--fps", type=float, default=None)
    fv.add_argument("--top-peaks", type=int, default=5)
    fv.add_argument("--wav-out", default=None)

    return parser


def main(argv: list[str] | None = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)
    try:
        if args.selftest:
            payload = cmd_selftest()
            print(json.dumps(payload))
            return 0 if payload["passed"] else 1
        if args.command == "analyze-rolling-shutter":
            print(json.dumps(cmd_rolling_shutter(args)))
            return 0
        if args.command == "analyze-frame-vibration":
            print(json.dumps(cmd_frame_vibration(args)))
            return 0
        parser.print_usage(sys.stderr)
        return 2
    except Exception as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())

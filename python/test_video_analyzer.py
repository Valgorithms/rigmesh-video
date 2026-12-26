from __future__ import annotations

import io
import json
import math
import os
import tempfile
import unittest
import wave
from contextlib import redirect_stdout
from pathlib import Path

import rigmesh_video_analyzer as analyzer


class VideoAnalyzerTest(unittest.TestCase):
    def test_rolling_shutter_recovers_frequency_and_writes_wav(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            pgm_path = Path(tmp) / "synthetic.pgm"
            wav_path = Path(tmp) / "out.wav"
            pgm_path.write_bytes(
                analyzer.build_synthetic_rolling_shutter_pgm(width=24, height=256, freq_hz=400.0, row_rate_hz=8000.0)
            )

            buf = io.StringIO()
            with redirect_stdout(buf):
                code = analyzer.main(
                    [
                        "analyze-rolling-shutter",
                        "--input",
                        str(pgm_path),
                        "--row-rate-hz",
                        "8000",
                        "--top-peaks",
                        "3",
                        "--wav-out",
                        str(wav_path),
                    ]
                )
            self.assertEqual(code, 0)
            payload = json.loads(buf.getvalue())
            self.assertEqual(payload["mode"], "rolling_shutter")
            self.assertEqual(payload["provenance"], "measured")
            self.assertAlmostEqual(payload["dominant_frequency_hz"], 400.0, delta=35.0)
            self.assertEqual(payload["wav_out"], "out.wav")
            self.assertTrue(wav_path.is_file())

            with wave.open(str(wav_path), "rb") as wf:
                self.assertEqual(wf.getnchannels(), 1)
                self.assertEqual(wf.getsampwidth(), 2)
                self.assertEqual(wf.getframerate(), 8000)
                self.assertEqual(wf.getnframes(), 256)

    def test_frame_vibration_recovers_temporal_frequency(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            raw_path = Path(tmp) / "frames.raw"
            width, height, frames, fps, target_hz = 8, 8, 120, 60.0, 10.0
            blob = bytearray()
            for f in range(frames):
                luma = int(round(128.0 + 50.0 * math.sin(2.0 * math.pi * target_hz * f / fps)))
                blob.extend(bytes([max(0, min(255, luma))]) * (width * height))
            raw_path.write_bytes(bytes(blob))

            buf = io.StringIO()
            with redirect_stdout(buf):
                code = analyzer.main(
                    [
                        "analyze-frame-vibration",
                        "--input",
                        str(raw_path),
                        "--width",
                        str(width),
                        "--height",
                        str(height),
                        "--channels",
                        "1",
                        "--fps",
                        str(fps),
                    ]
                )
            self.assertEqual(code, 0)
            payload = json.loads(buf.getvalue())
            self.assertEqual(payload["mode"], "frame_vibration")
            self.assertEqual(payload["frame_count"], frames)
            self.assertAlmostEqual(payload["dominant_frequency_hz"], target_hz, delta=1.0)

    def test_selftest_cli(self) -> None:
        buf = io.StringIO()
        with redirect_stdout(buf):
            code = analyzer.main(["--selftest"])
        self.assertEqual(code, 0)
        payload = json.loads(buf.getvalue())
        self.assertTrue(payload["passed"])
        self.assertEqual(payload["provenance"], "simulated")

    def test_missing_and_symlink_paths_rejected(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            missing = Path(tmp) / "nope.pgm"
            self.assertNotEqual(analyzer.main(["analyze-rolling-shutter", "--input", str(missing)]), 0)

            target = Path(tmp) / "real.pgm"
            target.write_bytes(analyzer.build_synthetic_rolling_shutter_pgm(width=8, height=16))
            link = Path(tmp) / "link.pgm"
            try:
                os.symlink(target, link)
            except OSError:
                return
            self.assertNotEqual(analyzer.main(["analyze-rolling-shutter", "--input", str(link)]), 0)


if __name__ == "__main__":
    unittest.main()

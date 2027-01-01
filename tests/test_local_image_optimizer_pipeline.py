"""Speed, queue-safety and admin-load behaviour of the local image optimizer."""

from __future__ import annotations

import hashlib
import json
import os
import shutil
import sqlite3
import struct
import zlib
import subprocess
import tempfile
import time
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
BRIDGE = ROOT / "wordpress/mu-plugins/hs-local-image-optimizer.php"
SRC = ROOT / "wordpress/mu-plugins/hs-local-image-optimizer/src"
PHP = shutil.which("php")

WP_STUBS = """
define('ABSPATH', '/');
define('HS_LOCAL_IMAGE_OPTIMIZER_ENABLED', true);
$GLOBALS['options'] = []; $GLOBALS['meta'] = []; $GLOBALS['scheduled'] = []; $GLOBALS['queued'] = [];
function add_filter(...$args) {}
function add_action(...$args) {}
function is_admin() { return false; }
function _get_cron_array() { return $GLOBALS['cron'] ?? []; }
function do_action(...$args) { $GLOBALS['actions'][] = $args; }
function apply_filters($hook, $value, ...$args) { return $value; }
function get_post_type($id) { return 'attachment'; }
function get_post_mime_type($id) { return 'image/jpeg'; }
function wp_get_post_parent_id($id) { return 0; }
function wp_generate_uuid4() { return 'owned-test-token'; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function add_option($key, $value, ...$args) {
    if (isset($GLOBALS['options'][$key])) { return false; }
    $GLOBALS['options'][$key] = $value; return true;
}
function delete_option($key) { unset($GLOBALS['options'][$key]); }
function get_post_meta($id, $key, $single = false) { return $GLOBALS['meta'][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$key] = $value; }
function delete_post_meta($id, $key) { unset($GLOBALS['meta'][$key]); }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function as_schedule_single_action($time, $hook, $args, $group, $unique) {
    $GLOBALS['scheduled'][] = ['delay' => $time - time(), 'args' => $args];
    return 1;
}
function as_enqueue_async_action($hook, $args, $group, $unique) { $GLOBALS['queued'][] = $args; return 1; }
"""


def run_php(code: str) -> dict:
    result = subprocess.run([PHP, "-r", code], capture_output=True, text=True, timeout=120)
    if result.returncode != 0:
        raise AssertionError(result.stderr or result.stdout)
    return json.loads(result.stdout)


def fake_jpeg(path: Path, width: int, height: int, payload: int) -> None:
    """A header-valid JPEG of a chosen byte size; encoders here are fakes."""
    comment = b"\xff\xfe" + struct.pack(">H", payload + 2) + os.urandom(payload)
    frame = b"\xff\xc0" + struct.pack(">HBHHB", 17, 8, height, width, 3) + bytes(
        [1, 0x11, 0, 2, 0x11, 0, 3, 0x11, 0]
    )
    path.write_bytes(b"\xff\xd8" + comment + frame + b"\xff\xd9")


def fake_encoder(path: Path, candidate: Path, delay: float) -> None:
    """Stand-in for cwebp/avifenc: waits, then writes the last argument."""
    path.write_text(
        f'#!/bin/sh\nsleep {delay}\nfor arg in "$@"; do out=$arg; done\ncp {candidate} "$out"\n',
        encoding="utf-8",
    )
    path.chmod(0o755)


def digest(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


class EncoderCommandTest(unittest.TestCase):
    def test_webp_uses_one_analysis_pass_at_unchanged_quality(self) -> None:
        commands = run_php(
            f"""
            require {json.dumps(str(SRC / 'class-hs-local-image-encoder-command.php'))};
            echo json_encode([
                HS_Local_Image_Encoder_Command::webp('/usr/bin/cwebp', '/a.jpg', '/a.webp', ['quality' => 88, 'lossless' => false]),
                HS_Local_Image_Encoder_Command::webp('/usr/bin/cwebp', '/a.png', '/a.webp', ['quality' => 100, 'lossless' => true]),
                HS_Local_Image_Encoder_Command::avif('/usr/bin/avifenc', '/a.jpg', '/a.avif', ['quantizer' => 24]),
            ]);
            """
        )
        lossy, lossless, avif = commands

        self.assertNotIn("-pass", lossy)
        self.assertEqual(lossy[lossy.index("-q") + 1], "88")
        self.assertEqual(lossy[lossy.index("-m") + 1], "6")
        self.assertIn("-sharp_yuv", lossy)
        self.assertIn("-lossless", lossless)
        self.assertEqual(lossless[lossless.index("-m") + 1], "4")
        self.assertEqual(lossless[lossless.index("-q") + 1], "100")
        # AVIF quality settings are deliberately untouched.
        self.assertEqual(avif[avif.index("--speed") + 1], "4")
        self.assertEqual(avif[avif.index("--min") + 1], "24")
        self.assertEqual(avif[avif.index("--max") + 1], "24")


class ProcessRunnerTest(unittest.TestCase):
    def run_many(self, commands: str, concurrency: int, timeout: int = 30, niceness: int = 0) -> dict:
        return run_php(
            f"""
            require {json.dumps(str(SRC / 'class-hs-local-image-process-runner.php'))};
            $started = hrtime(true);
            $results = HS_Local_Image_Process_Runner::run_many({commands}, {concurrency}, {timeout}, {niceness});
            echo json_encode(['seconds' => (hrtime(true) - $started) / 1e9, 'results' => $results]);
            """
        )

    def test_commands_run_in_parallel_and_keep_their_keys(self) -> None:
        commands = "['a' => ['/bin/sleep', '0.5'], 'b' => ['/bin/sleep', '0.5'], 'c' => ['/bin/sleep', '0.5'], 'd' => ['/bin/sleep', '0.5']]"

        parallel = self.run_many(commands, 4)
        serial = self.run_many(commands, 1)

        self.assertEqual(list(parallel["results"]), ["a", "b", "c", "d"])
        self.assertEqual({r["status"] for r in parallel["results"].values()}, {"success"})
        self.assertLess(parallel["seconds"], 1.5)
        self.assertGreaterEqual(serial["seconds"], 2.0)

    def test_one_broken_command_does_not_fail_the_batch(self) -> None:
        outcome = self.run_many(
            "['ok' => ['/bin/true'], 'exit' => ['/bin/false'], 'missing' => ['/missing/encoder'], 'slow' => ['/bin/sleep', '20']]",
            4,
            timeout=1,
        )
        statuses = {key: result["status"] for key, result in outcome["results"].items()}

        self.assertEqual(
            statuses,
            {"ok": "success", "exit": "failed_exit", "missing": "failed_missing_binary", "slow": "failed_timeout"},
        )
        self.assertLess(outcome["seconds"], 5)

    def test_encoders_can_run_below_web_request_priority(self) -> None:
        normal = self.run_many("['nice' => ['/usr/bin/nice']]", 1)["results"]["nice"]
        lowered = self.run_many("['nice' => ['/usr/bin/nice']]", 1, niceness=10)["results"]["nice"]

        self.assertEqual(lowered["status"], "success")
        self.assertEqual(int(lowered["stdout"]), min(19, int(normal["stdout"]) + 10))


def fake_png(path: Path, color_type: int, payload: int) -> None:
    """A header-valid PNG with the given IHDR color type, padded by a text chunk."""
    def chunk(kind: bytes, data: bytes) -> bytes:
        return struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data) & 0xFFFFFFFF)
    ihdr = struct.pack(">IIBBBBB", 64, 48, 8, color_type, 0, 0, 0)
    text = b"Comment\x00" + os.urandom(payload).hex().encode()[:payload]
    path.write_bytes(b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", ihdr) + chunk(b"tEXt", text) + chunk(b"IDAT", zlib.compress(b"")) + chunk(b"IEND", b""))


class TransparencyProfileTest(unittest.TestCase):
    """An alpha channel alone does not make a PNG transparent: opaque ones get the graphic profile and AVIF."""

    def process(self, color_type: int, identify: str | None) -> tuple[dict, str, str, str]:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / "graphic.png"
            fake_png(source, color_type, 20000)
            fake_jpeg(root / "webp-candidate", 64, 48, 2000)
            fake_jpeg(root / "avif-candidate", 64, 48, 200)
            for name in ("cwebp", "avifenc"):
                script = root / name
                script.write_text(
                    f'#!/bin/sh\necho "$@" >> {root / (name + ".log")}\nfor arg in "$@"; do out=$arg; done\n'
                    f'cp {root / (name.replace("cwebp", "webp").replace("avifenc", "avif") + "-candidate")} "$out"\n',
                    encoding="utf-8",
                )
                script.chmod(0o755)
            identify_path = root / "identify"
            if identify is not None:
                identify_path.write_text(f'#!/bin/sh\necho "$@" >> {root / "identify.log"}\nprintf {identify}\n', encoding="utf-8")
                identify_path.chmod(0o755)
            outcome = run_php(
                f"""
                foreach (['class-hs-local-image-profile-selector', 'CandidatePublisher', 'class-hs-local-image-encoder-command', 'class-hs-local-image-process-runner', 'class-hs-local-image-worker'] as $file) {{
                    require {json.dumps(str(SRC))} . '/' . $file . '.php';
                }}
                $worker = new HS_Local_Image_Worker({json.dumps(str(root / 'cwebp'))}, {json.dumps(str(root / 'avifenc'))}, 30, 4, 0, {json.dumps(str(identify_path))});
                echo json_encode($worker->process({json.dumps(str(source))}, ['post_type' => 'post']));
                """
            )
            webp_log = (root / "cwebp.log").read_text(encoding="utf-8")
            identify_log = (root / "identify.log").read_text(encoding="utf-8") if (root / "identify.log").exists() else ""
            avif_log = (root / "avifenc.log").read_text(encoding="utf-8") if (root / "avifenc.log").exists() else ""
            return outcome, webp_log, identify_log, avif_log

    def test_rgba_png_with_opaque_alpha_is_a_graphic_with_avif(self) -> None:
        result, webp, identify, avif = self.process(6, "true")
        self.assertEqual("text_graphic", result["profile"])
        # 4:4:4 AVIF at q18 matched WebP q90 on SSIMULACRA2 at 19% fewer bytes.
        self.assertIn("--min 18 --max 18", avif)
        self.assertIn("-q 90", webp)
        self.assertNotIn("-lossless", webp)
        self.assertEqual("published", result["avif"]["status"])
        self.assertIn("%[opaque]", identify)

    def test_really_transparent_png_stays_lossless_without_avif(self) -> None:
        result, webp, _, avif = self.process(6, "false")
        self.assertEqual("", avif)
        self.assertEqual("transparent_ui", result["profile"])
        self.assertIn("-lossless", webp)
        self.assertNotEqual("published", result.get("avif", {}).get("status"))

    def test_without_identify_alpha_png_keeps_the_lossless_profile(self) -> None:
        result, webp, _, _ = self.process(6, None)
        self.assertEqual("transparent_ui", result["profile"])
        self.assertIn("-lossless", webp)

    def test_png_without_alpha_skips_the_check_and_gets_avif(self) -> None:
        result, webp, identify, _ = self.process(2, "false")
        self.assertEqual("text_graphic", result["profile"])
        self.assertEqual("published", result["avif"]["status"])
        self.assertEqual("", identify)


class LosslessFallbackTest(unittest.TestCase):
    """Lossless method 4 is fast but can miss most of the saving on large screenshots."""

    def process(self, color_type: int, fast: int, thorough: int, thorough_exit: int = 0) -> tuple[dict, list[str], int | None]:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / "screenshot.png"
            fake_png(source, color_type, 20000)
            fake_jpeg(root / "4", 64, 48, fast)
            fake_jpeg(root / "6", 64, 48, thorough)
            encoder = root / "cwebp"
            encoder.write_text(
                f"""#!/bin/sh
                for arg in "$@"; do
                    [ "$previous" = "-m" ] && method=$arg
                    previous=$arg; out=$arg
                done
                echo "$method" >> {root}/methods
                [ "$method" = 6 ] && [ {thorough_exit} != 0 ] && exit {thorough_exit}
                cp {root}/$method "$out"
                """,
                encoding="utf-8",
            )
            encoder.chmod(0o755)
            before = digest(source)
            result = run_php(
                f"""
                {WP_STUBS}
                require {json.dumps(str(BRIDGE))};
                $worker = new HS_Local_Image_Worker({json.dumps(str(encoder))}, '/missing/avif', 30, 4, 0, '/missing/identify');
                echo json_encode($worker->process({json.dumps(str(source))}, ['post_type' => 'post']));
                """
            )
            self.assertEqual(digest(source), before)
            self.assertEqual(list(root.glob("*.tmp.*")), [])
            sidecar = Path(str(source) + ".webp")
            return (
                result["webp"],
                (root / "methods").read_text(encoding="utf-8").split(),
                sidecar.stat().st_size if sidecar.exists() else None,
            )

    def test_unproductive_fast_encode_falls_back_to_the_thorough_one(self) -> None:
        for fast in (19500, 25000):  # below the 5% saving, and larger than the source
            with self.subTest(fast=fast):
                result, methods, size = self.process(6, fast=fast, thorough=10000)
                self.assertEqual(methods, ["4", "6"])
                self.assertEqual(result["status"], "published")
                self.assertEqual(result["candidate_bytes"], size)
                self.assertLess(size, 11000)

    def test_productive_fast_encode_is_kept_without_a_second_run(self) -> None:
        result, methods, size = self.process(6, fast=15000, thorough=10000)
        self.assertEqual(methods, ["4"])
        self.assertEqual(result["status"], "published")
        self.assertGreater(size, 15000)

    def test_image_that_neither_method_shrinks_gets_no_sidecar(self) -> None:
        result, methods, size = self.process(6, fast=25000, thorough=24000)
        self.assertEqual(methods, ["4", "6"])
        self.assertEqual(result["status"], "skipped_not_smaller")
        self.assertIsNone(size)

    def test_failed_thorough_encode_is_reported_for_a_retry(self) -> None:
        result, methods, size = self.process(6, fast=25000, thorough=10000, thorough_exit=1)
        self.assertEqual(methods, ["4", "6"])
        self.assertEqual(result["status"], "failed_exit")
        self.assertIsNone(size)

    def test_lossy_graphics_are_encoded_once(self) -> None:
        result, methods, _ = self.process(2, fast=10000, thorough=25000)
        self.assertEqual(methods, ["6"])
        self.assertEqual(result["status"], "skipped_not_smaller")


class WorkerBatchTest(unittest.TestCase):
    def test_only_confirmed_deck_jpeg_crops_avoid_unproductive_encoding(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            crop = root / "koloda-warrior-640x360.jpg"
            original = root / "deck-original-640x360.jpg"
            photo = root / "photo-640x360.jpg"
            small = root / "deck-small-80x60.jpg"
            for path in (crop, original, photo):
                fake_jpeg(path, 640, 360, 20000)
            fake_jpeg(small, 80, 60, 20000)
            before = digest(crop)
            results = run_php(
                f"""
                {WP_STUBS}
                require {json.dumps(str(BRIDGE))};
                $worker = new HS_Local_Image_Worker('/missing/webp', '/missing/avif');
                $sources = {json.dumps([str(p) for p in (crop, original, photo, small)])};
                $context = ['subsizes' => array_map('basename', [$sources[0], $sources[2], $sources[3]])];
                $out = array_values($worker->process_many($sources, $context));
                $out[] = $worker->process($sources[0]);
                echo json_encode($out);
                """
            )
            self.assertEqual(results[0]["status"], "skipped_deck_crop")
            for result in results[1:]:
                self.assertEqual(result["webp"]["status"], "failed_missing_binary")
            self.assertEqual(digest(crop), before)
            self.assertFalse(Path(str(crop) + ".webp").exists())

    def test_batch_encodes_in_parallel_without_touching_sources(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            fake_jpeg(root / "webp-candidate", 64, 48, 2000)
            fake_jpeg(root / "avif-candidate", 64, 48, 200)
            fake_encoder(root / "cwebp", root / "webp-candidate", 0.4)
            fake_encoder(root / "avifenc", root / "avif-candidate", 0.4)
            sources = []
            for index in range(6):
                source = root / f"photo-{index}.jpg"
                fake_jpeg(source, 64, 48, 20000)
                sources.append(source)
            before = {str(source): digest(source) for source in sources}
            missing = str(root / "missing.jpg")

            outcome = run_php(
                f"""
                foreach (['class-hs-local-image-profile-selector', 'CandidatePublisher', 'class-hs-local-image-encoder-command', 'class-hs-local-image-process-runner', 'class-hs-local-image-worker'] as $file) {{
                    require {json.dumps(str(SRC))} . '/' . $file . '.php';
                }}
                $worker = new HS_Local_Image_Worker({json.dumps(str(root / 'cwebp'))}, {json.dumps(str(root / 'avifenc'))}, 30);
                $sources = json_decode({json.dumps(json.dumps([*before, missing]))}, true);
                $started = hrtime(true);
                $results = $worker->process_many($sources, ['post_type' => 'post']);
                $seconds = (hrtime(true) - $started) / 1e9;
                $again = $worker->process_many($sources, ['post_type' => 'post']);
                echo json_encode(['seconds' => $seconds, 'results' => $results, 'again' => $again]);
                """
            )

            # Twelve 0.4 s encodes take 4.8 s one by one.
            self.assertLess(outcome["seconds"], 3.0)
            self.assertEqual(list(outcome["results"]), [*before, missing])
            for source in before:
                result = outcome["results"][source]
                self.assertEqual(result["profile"], "photo_art")
                self.assertEqual(result["webp"]["status"], "published")
                self.assertEqual(result["avif"]["status"], "published")
                self.assertEqual(outcome["again"][source]["webp"]["status"], "skipped_up_to_date")
                self.assertEqual(outcome["again"][source]["avif"]["status"], "skipped_up_to_date")
                self.assertEqual(digest(Path(source)), before[source])
                self.assertTrue(Path(source + ".webp").is_file())
                self.assertTrue(Path(source + ".avif").is_file())
            self.assertEqual(outcome["results"][missing], {"status": "failed_missing_source"})
            self.assertEqual(list(root.glob("*.tmp.*")), [])

    def test_avif_must_still_beat_the_published_webp(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            fake_jpeg(root / "candidate", 64, 48, 2000)
            fake_encoder(root / "cwebp", root / "candidate", 0)
            fake_encoder(root / "avifenc", root / "candidate", 0)
            source = root / "photo.jpg"
            fake_jpeg(source, 64, 48, 20000)

            result = run_php(
                f"""
                foreach (['class-hs-local-image-profile-selector', 'CandidatePublisher', 'class-hs-local-image-encoder-command', 'class-hs-local-image-process-runner', 'class-hs-local-image-worker'] as $file) {{
                    require {json.dumps(str(SRC))} . '/' . $file . '.php';
                }}
                $worker = new HS_Local_Image_Worker({json.dumps(str(root / 'cwebp'))}, {json.dumps(str(root / 'avifenc'))}, 30);
                echo json_encode($worker->process({json.dumps(str(source))}, ['post_type' => 'post']));
                """
            )

            self.assertEqual(result["webp"]["status"], "published")
            self.assertEqual(result["avif"]["status"], "skipped_not_smaller")
            self.assertFalse(Path(str(source) + ".avif").exists())


class QueueSafetyTest(unittest.TestCase):
    def run_bridge(self, body: str) -> dict:
        return run_php(
            f"""
            {WP_STUBS}
            function get_attached_file($id, $unfiltered = false) {{ return $GLOBALS['attached_file'] ?? '/test/missing.jpg'; }}
            function wp_get_attachment_metadata($id) {{ return ['sizes' => []]; }}
            require {json.dumps(str(BRIDGE))};
            {body}
            echo json_encode([
                'scheduled' => $GLOBALS['scheduled'],
                'queued' => $GLOBALS['queued'],
                'meta' => $GLOBALS['meta'],
                'result' => json_decode($GLOBALS['meta']['_hs_local_image_optimizer_result'] ?? 'null', true),
            ]);
            """
        )

    def test_attachment_keeps_primary_and_original_even_if_also_listed_as_sizes(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            names = ["deck-scaled.jpg", "deck.jpg", "deck-640x360.jpg"]
            for name in names:
                fake_jpeg(root / name, 640, 360, 20000)
            metadata = {"original_image": names[1], "sizes": {name: {"file": name} for name in names}}
            result = run_php(
                f"""
                {WP_STUBS}
                function get_attached_file($id, $unfiltered = false) {{ return {json.dumps(str(root / names[0]))}; }}
                function wp_get_attachment_metadata($id) {{ return json_decode({json.dumps(json.dumps(metadata))}, true); }}
                require {json.dumps(str(BRIDGE))};
                HS_Local_Image_Optimizer_WordPress::process_attachment(42, 4);
                echo $GLOBALS['meta']['_hs_local_image_optimizer_result'];
                """
            )
            # Invalid JPEG payloads expose any attempted encode, even without cwebp installed.
            for name in names[:2]:
                self.assertTrue(result["files"][name]["webp"]["status"].startswith("failed_"))
            self.assertEqual(result["files"][names[2]]["status"], "skipped_deck_crop")

    def test_import_without_metadata_still_optimizes_and_cleans_its_primary_file(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            source = Path(directory) / "import.jpg"
            fake_jpeg(source, 64, 48, 20000)
            sidecar = Path(str(source) + ".webp")
            fake_jpeg(sidecar, 64, 48, 2000)
            state = run_php(
                f"""
                {WP_STUBS}
                function get_attached_file($id, $unfiltered = false) {{ return {json.dumps(str(source))}; }}
                function wp_get_attachment_metadata($id) {{ return false; }}
                function wp_delete_file($file) {{ unlink($file); }}
                require {json.dumps(str(BRIDGE))};
                HS_Local_Image_Optimizer_WordPress::process_attachment(42, 4);
                HS_Local_Image_Optimizer_WordPress::delete_sidecars(42);
                echo $GLOBALS['meta']['_hs_local_image_optimizer_result'];
                """
            )
            # The current WebP was recognised, so the file itself was processed.
            self.assertIn("files", state)
            self.assertEqual(state["files"][source.name]["webp"]["status"], "skipped_up_to_date")
            self.assertFalse(sidecar.exists())
            self.assertTrue(source.exists())

    def test_ready_sidecars_are_announced_for_cache_invalidation(self) -> None:
        state = self.run_bridge(
            """
            $GLOBALS['attached_file'] = '/uploads/2026/12/cover.jpg';
            $finish = new ReflectionMethod('HS_Local_Image_Optimizer_WordPress', 'finish');
            $files = [
                'cover.jpg' => ['webp' => ['status' => 'published'], 'avif' => ['status' => 'published']],
                'cover-300.jpg' => ['webp' => ['status' => 'skipped_up_to_date'], 'avif' => ['status' => 'failed_exit']],
                'cover-150.jpg' => ['webp' => ['status' => 'skipped_not_smaller'], 'avif' => ['status' => 'skipped_profile']],
            ];
            // The archive backfill runs jobs directly, without a queue mark.
            $finish->invoke(null, 41, ['status' => 'processed', 'files' => $files]);
            $GLOBALS['meta']['_hs_local_image_optimizer_queued_at'] = time();
            // One broken size must not hide the sidecars that visitors already need.
            $finish->invoke(null, 42, ['status' => 'failed_retries', 'files' => $files]);
            $finish->invoke(null, 43, ['status' => 'processed', 'files' => ['cover-150.jpg' => $files['cover-150.jpg']]]);
            $GLOBALS['meta']['ready'] = array_values(array_filter(
                $GLOBALS['actions'], fn($a) => 'hs_local_image_optimizer_sidecars_ready' === $a[0]
            ));
            """
        )

        self.assertEqual(
            state["meta"]["ready"],
            [["hs_local_image_optimizer_sidecars_ready", 42, ["/uploads/2026/12/cover.jpg", "/uploads/2026/12/cover-300.jpg"]]],
        )

    def test_busy_worker_never_consumes_the_failure_budget(self) -> None:
        state = self.run_bridge(
            """
            $GLOBALS['options']['hs_local_image_optimizer_worker_lock'] = ['token' => 'other', 'created_at' => time()];
            $GLOBALS['meta']['_hs_local_image_optimizer_queued_at'] = time() - 600;
            HS_Local_Image_Optimizer_WordPress::process_attachment(42, 4);
            """
        )

        # Attempt 4 used to end as failed_retries: worker_busy.
        self.assertIsNone(state["result"])
        self.assertEqual(state["scheduled"], [{"delay": 30, "args": [42, 4]}])

    def test_busy_wait_is_bounded(self) -> None:
        state = self.run_bridge(
            """
            $GLOBALS['options']['hs_local_image_optimizer_worker_lock'] = ['token' => 'other', 'created_at' => time()];
            $GLOBALS['meta']['_hs_local_image_optimizer_queued_at'] = time() - 7300;
            HS_Local_Image_Optimizer_WordPress::process_attachment(42, 0);
            """
        )

        self.assertEqual(state["scheduled"], [])
        self.assertEqual(state["result"], {"status": "failed_retries", "reason": "worker_busy"})

    def recover(self, setup: str) -> dict:
        return self.run_bridge(
            f"""
            function as_next_scheduled_action($hook, $args, $group) {{ return $GLOBALS['pending'] ?? false; }}
            function wp_date($format, $time) {{ return gmdate($format, $time); }}
            $GLOBALS['wpdb'] = new class {{
                public string $postmeta = 'wp_postmeta';
                public function prepare(string $query, ...$args): string {{ return $query; }}
                public string $posts = 'wp_posts';
                public function get_col(string $query): array {{
                    $missed = str_contains($query, $this->posts);
                    return $missed ? ($GLOBALS['missed'] ?? []) : ($GLOBALS['lost'] ?? ['42']);
                }}
            }};
            {setup}
            HS_Local_Image_Optimizer_WordPress::requeue_lost_attachments();
            """
        )

    def test_lost_job_is_queued_again(self) -> None:
        state = self.recover("")

        self.assertEqual(state["queued"], [[42, 0]])
        self.assertEqual(state["meta"]["_hs_local_image_optimizer_requeues"], 1)
        self.assertIsNone(state["result"])

    def test_lock_of_a_killed_worker_does_not_block_recovery(self) -> None:
        state = self.recover(
            "$GLOBALS['options']['hs_local_image_optimizer_worker_lock'] = ['token' => 'dead', 'created_at' => time() - 901];"
        )

        self.assertEqual(state["queued"], [[42, 0]])

    def test_expired_lock_is_taken_over_by_the_next_job(self) -> None:
        state = self.run_bridge(
            """
            $GLOBALS['options']['hs_local_image_optimizer_worker_lock'] = ['token' => 'dead', 'created_at' => time() - 901];
            HS_Local_Image_Optimizer_WordPress::process_attachment(42, 0);
            """
        )

        # The job ran (missing source -> ordinary retry) instead of waiting.
        self.assertEqual(state["scheduled"], [{"delay": 60, "args": [42, 1]}])

    def test_lost_job_recovery_is_bounded(self) -> None:
        state = self.recover("$GLOBALS['meta']['_hs_local_image_optimizer_requeues'] = 3;")

        self.assertEqual(state["queued"], [])
        self.assertEqual(state["result"], {"status": "failed_retries", "reason": "job_lost"})

    def test_waiting_jobs_are_not_duplicated_by_recovery(self) -> None:
        for setup in (
            "$GLOBALS['pending'] = true;",
            "$GLOBALS['cron'] = [time() => ['hs_local_image_optimizer_process_attachment' => []]];",
            "$GLOBALS['options']['hs_local_image_optimizer_worker_lock'] = ['token' => 'other', 'created_at' => time()];",
        ):
            with self.subTest(setup=setup):
                state = self.recover(setup)
                self.assertEqual(state["queued"], [])
                self.assertNotIn("_hs_local_image_optimizer_requeues", state["meta"])

    def test_attachment_that_never_reached_the_queue_is_queued(self) -> None:
        state = self.recover("$GLOBALS['lost'] = []; $GLOBALS['missed'] = ['77', '78'];")

        self.assertEqual(state["queued"], [[77, 0], [78, 0]])
        self.assertGreater(state["meta"]["_hs_local_image_optimizer_queued_at"], 0)
        # A first queueing is not a lost job and keeps the whole recovery budget.
        self.assertNotIn("_hs_local_image_optimizer_requeues", state["meta"])

    def test_never_queued_attachments_wait_for_an_idle_queue(self) -> None:
        state = self.recover("$GLOBALS['lost'] = []; $GLOBALS['missed'] = ['77']; $GLOBALS['pending'] = true;")

        self.assertEqual(state["queued"], [])

    def test_only_recent_unprocessed_uploads_count_as_missed(self) -> None:
        query = run_php(
            f"""
            {WP_STUBS}
            function wp_date($format, $time) {{ return gmdate($format, $time + 10800); }} // Moscow, as in production
            function as_next_scheduled_action(...$args) {{ return false; }}
            $GLOBALS['wpdb'] = new class {{
                public string $postmeta = 'wp_postmeta';
                public string $posts = 'wp_posts';
                public array $queries = [];
                public function prepare(string $query, ...$args): string {{
                    return vsprintf(str_replace('%s', "'%s'", $query), $args);
                }}
                public function get_col(string $query): array {{ $this->queries[] = $query; return []; }}
            }};
            require {json.dumps(str(BRIDGE))};
            HS_Local_Image_Optimizer_WordPress::requeue_lost_attachments();
            echo json_encode(end($GLOBALS['wpdb']->queries));
            """
        )
        hour, day = 3600, 86400

        def stored(age: int) -> str:  # post_date is site-local, not UTC
            return time.strftime("%Y-%m-%d %H:%M:%S", time.gmtime(time.time() + 10800 - age))

        uploads = {  # id: (age, mime, type, meta keys)
            1: (hour, "image/jpeg", "attachment", []),
            2: (6 * day, "image/png", "attachment", ["_wp_attached_file"]),
            3: (60, "image/png", "attachment", []),  # its own request may still queue it
            4: (90 * day, "image/jpeg", "attachment", []),  # archive: not for the hourly sweep
            5: (hour, "image/jpeg", "attachment", ["_hs_local_image_optimizer_queued_at"]),
            6: (hour, "image/jpeg", "attachment", ["_hs_local_image_optimizer_finished_at"]),
            7: (hour, "image/webp", "attachment", []),
            8: (hour, "image/jpeg", "post", []),
        }
        with sqlite3.connect(":memory:") as db:
            db.execute("CREATE TABLE wp_posts (ID, post_type, post_status, post_mime_type, post_date)")
            db.execute("CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id, meta_key, meta_value)")
            for post_id, (age, mime, kind, keys) in uploads.items():
                db.execute("INSERT INTO wp_posts VALUES (?, ?, 'inherit', ?, ?)", (post_id, kind, mime, stored(age)))
                db.executemany("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, ?, '1')", [(post_id, key) for key in keys])
            missed = {row[0] for row in db.execute(query)}
            db.executemany(
                "INSERT INTO wp_posts VALUES (?, 'attachment', 'inherit', 'image/png', ?)",
                [(100 + n, stored(day)) for n in range(50)],
            )
            batch = db.execute(query).fetchall()

        self.assertEqual(missed, {1, 2})
        self.assertEqual(len(batch), 20)


class DeploymentSafetyTest(unittest.TestCase):
    def test_half_deployed_plugin_stays_inactive_instead_of_failing(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            shutil.copy(BRIDGE, root / BRIDGE.name)
            shutil.copytree(SRC, root / "hs-local-image-optimizer/src")
            (root / "hs-local-image-optimizer/src/class-hs-local-image-worker.php").unlink()

            state = run_php(
                f"""
                define('ABSPATH', '/');
                $GLOBALS['hooks'] = 0;
                function add_filter(...$args) {{ $GLOBALS['hooks']++; }}
                function add_action(...$args) {{ $GLOBALS['hooks']++; }}
                function is_admin() {{ return false; }}
                require {json.dumps(str(root / BRIDGE.name))};
                echo json_encode(['hooks' => $GLOBALS['hooks'], 'worker' => class_exists('HS_Local_Image_Worker', false)]);
                """
            )

        self.assertEqual(state, {"hooks": 0, "worker": False})


class AdminLoadTest(unittest.TestCase):
    ADMIN_STUBS = """
    function esc_html($text) { return htmlspecialchars((string) $text); }
    function size_format($bytes, $decimals = 0) { return $bytes . ' B'; }
    function number_format_i18n($number, $decimals = 0) { return number_format((float) $number, $decimals); }
    """

    def test_finished_attachment_stores_its_sizes(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            source = Path(directory) / "cover.jpg"
            fake_jpeg(source, 64, 48, 20000)
            fake_jpeg(Path(str(source) + ".webp"), 64, 48, 2000)

            state = run_php(
                f"""
                {WP_STUBS}
                function get_attached_file($id, $unfiltered = false) {{ return {json.dumps(str(source))}; }}
                function wp_get_attachment_metadata($id) {{ return ['sizes' => []]; }}
                require {json.dumps(str(BRIDGE))};
                $finish = new ReflectionMethod('HS_Local_Image_Optimizer_WordPress', 'finish');
                $GLOBALS['meta']['_hs_local_image_optimizer_requeues'] = 2;
                $finish->invoke(null, 42, ['status' => 'processed']);
                echo json_encode($GLOBALS['meta']);
                """
            )

        stats = state["_hs_local_image_optimizer_stats"]
        self.assertEqual(stats["status"], "available")
        self.assertEqual(stats["primary"]["webp_files"], 1)
        self.assertEqual(stats["primary"]["webp_saved_percent"], 89.9)
        self.assertNotIn("_hs_local_image_optimizer_requeues", state)

    def test_media_list_reads_stored_sizes_without_the_filesystem(self) -> None:
        stored = {
            "status": "available", "files": 1, "source_bytes": 1000,
            "webp_bytes": 400, "webp_files": 1, "webp_saved_bytes": 600, "webp_saved_percent": 60.0,
            "avif_bytes": 400, "avif_files": 0, "avif_saved_bytes": 600, "avif_saved_percent": 60.0,
        }
        stored["primary"] = dict(stored)

        html = run_php(
            f"""
            {WP_STUBS}
            {self.ADMIN_STUBS}
            function get_attached_file($id, $unfiltered = false) {{ throw new RuntimeException('filesystem was read'); }}
            function wp_get_attachment_metadata($id) {{ throw new RuntimeException('metadata was read'); }}
            require {json.dumps(str(BRIDGE))};
            $GLOBALS['meta']['_hs_local_image_optimizer_stats'] = json_decode({json.dumps(json.dumps(stored))}, true);
            ob_start();
            HS_Local_Image_Admin_Media_UI::render_column('hs_image_savings', 42);
            echo json_encode(['html' => ob_get_clean()]);
            """
        )["html"]

        self.assertIn("WebP 400 B", html)
        self.assertIn("60.0%", html)

    def test_unmeasured_attachment_is_measured_once_and_stored(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            source = Path(directory) / "legacy.jpg"
            fake_jpeg(source, 64, 48, 20000)

            state = run_php(
                f"""
                {WP_STUBS}
                {self.ADMIN_STUBS}
                function get_attached_file($id, $unfiltered = false) {{ return {json.dumps(str(source))}; }}
                function wp_get_attachment_metadata($id) {{ return ['sizes' => []]; }}
                require {json.dumps(str(BRIDGE))};
                ob_start();
                HS_Local_Image_Admin_Media_UI::render_column('hs_image_savings', 42);
                ob_end_clean();
                echo json_encode($GLOBALS['meta']);
                """
            )

        self.assertEqual(state["_hs_local_image_optimizer_stats"]["status"], "available")

    def test_badge_repaints_are_coalesced_per_frame(self) -> None:
        source = (SRC / "class-hs-local-image-admin-media-ui.php").read_text(encoding="utf-8")

        self.assertIn("requestAnimationFrame", source)
        self.assertIn("new MutationObserver(schedulePaint)", source)
        self.assertNotIn("new MutationObserver(paintSavingsBadges)", source)


if __name__ == "__main__":
    unittest.main()

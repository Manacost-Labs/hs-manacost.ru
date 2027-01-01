import json
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
BRIDGE = ROOT / "wordpress/mu-plugins/hs-local-image-optimizer.php"


class LocalImageOptimizerQueuePolicyTest(unittest.TestCase):
    def test_scheduler_recovery_keeps_each_attachment_and_the_busy_worker_retry(self):
        script = r"""
            define('ABSPATH', '/');
            define('HS_LOCAL_IMAGE_OPTIMIZER_ENABLED', true);
            function add_filter($hook, $callback, ...$args) { $GLOBALS['filters'][$hook] = $callback; }
            function apply_filters($hook, $enabled, $meta, $id, $context) {
                return $hook === 'hs_local_image_optimizer_should_queue' && $id === 41;
            }
            function add_action(...$args) {}
            function is_admin() { return false; }
            function do_action($hook, $msg) { $GLOBALS['logs'][] = $msg; }
            function get_post_type($id) { return 'attachment'; }
            function get_post_mime_type($id) { return 'image/jpeg'; }
            function update_post_meta($id, $key, $value) {
                if ($key === '_hs_local_image_optimizer_result') { $GLOBALS['failure'][$id] = json_decode($value, true); }
            }
            function wp_json_encode($value) { return json_encode($value); }
            function get_post_meta(...$args) { return time(); }
            function get_option(...$args) { return ['token'=>'busy', 'created_at'=>time()]; }
            function wp_generate_uuid4() { return 'fixture'; }
            function add_option(...$args) { return false; }
            function as_enqueue_async_action($hook, $args, $group, $unique) {
                if ($unique) { return 0; }
                if ($args[0] === 43) { throw new RuntimeException('private'); }
                return $args[0] === 41 ? 12 : 0;
            }
            function as_schedule_single_action(...$args) { return 0; }
            function as_has_scheduled_action(...$args) { return true; } // Includes running actions.
            function as_get_scheduled_actions($params, $format) {
                return $params['status'] === 'pending' && $params['args'] === [44, 0] ? [27] : [];
            }
            function wp_next_scheduled($hook, $args) { return $args === [45, 0] ? time() : false; }
            function wp_schedule_single_event($time, $hook, $args) {
                if ($args[0] === 46) { return false; }
                $GLOBALS['cron'][] = [$args, $time - time()];
                return true;
            }
            require $argv[1];
            foreach ([40, 41] as $id) { $filters['wp_generate_attachment_metadata'](['sizes'=>[]], $id); }
            HS_Local_Image_Optimizer_WordPress::flush_pending_queue();
            foreach (range(42, 46) as $id) {
                try { HS_Local_Image_Optimizer_WordPress::queue_attachment($id); }
                catch (Throwable $e) { $GLOBALS['logs'][] = 'exception escaped'; }
            }
            HS_Local_Image_Optimizer_WordPress::process_attachment(47, 2);
            echo json_encode([$GLOBALS['cron'] ?? [], $GLOBALS['logs'], $GLOBALS['failure'] ?? []]);
        """
        result = subprocess.run(['php', '-r', script, str(BRIDGE)], check=True, text=True, capture_output=True)
        jobs, logs, failures = json.loads(result.stdout)
        self.assertEqual([args for args, delay in jobs], [[42, 0], [43, 0], [47, 2]])
        self.assertIn(jobs[-1][1], (29, 30))
        self.assertEqual(failures, {"46": {"status": "failed_schedule", "attempt": 0}})
        self.assertTrue(any("queued id=41" in msg for msg in logs))
        self.assertTrue(any("failed" in msg and "46" in msg for msg in logs))
        self.assertFalse(any("queued id=46" in msg or "exception escaped" in msg for msg in logs))


if __name__ == "__main__":
    unittest.main()

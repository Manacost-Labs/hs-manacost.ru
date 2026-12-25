"""Run the scheduled Google index check against a local WordPress boundary."""
from pathlib import Path
import subprocess
import unittest


class IndexPilotInspectionTest(unittest.TestCase):
    def run_case(self, case):
        result = subprocess.run(
            ["php", "tests/fixtures/indexpilot-inspection.php", case],
            cwd=Path(__file__).resolve().parents[1], text=True,
            capture_output=True, timeout=15,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    def test_results_survive_a_killed_process(self):
        self.run_case("killed")

    def test_slow_google_is_split_into_short_runs(self):
        self.run_case("slow")

    def test_error_keeps_progress_and_waits_for_the_next_day(self):
        self.run_case("error")

    def test_one_silent_page_does_not_stop_the_others(self):
        self.run_case("silent")

    def test_outage_keeps_known_reasons_and_ends_the_day(self):
        self.run_case("outage")

    def test_pages_without_an_answer_do_not_block_the_rest(self):
        self.run_case("stuck")

    def test_separate_failures_do_not_end_the_day(self):
        self.run_case("scattered")

    def test_pages_closed_from_search_are_not_checked(self):
        self.run_case("closed")

    def test_encoded_address_is_asked_the_way_google_stores_it(self):
        self.run_case("encoded")

    def test_reason_explains_what_to_do(self):
        self.run_case("reason")


if __name__ == "__main__":
    unittest.main()

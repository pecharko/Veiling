"""Regression contract: archived and live statistics must both count."""
import unittest
from pathlib import Path

PAGE = (Path(__file__).resolve().parents[1] / "catalogus-public/admin/statistieken.php").read_text()

class ArchivedStatisticsDashboardTest(unittest.TestCase):
    def test_recent_totals_and_top_ten_use_all_storage_tiers(self):
        for suffix in ("week_totals", "day_totals", "daily", "week_lot_totals", "lot_totals"):
            self.assertIn(f"FROM visitor_stats_{suffix}", PAGE)
        self.assertIn("modify('monday this week')", PAGE)
        self.assertIn("modify('-4 weeks')", PAGE)
        self.assertIn("GROUP BY l.id, l.lot_number, l.title ORDER BY views DESC", PAGE)

    def test_daily_and_weekly_charts_use_the_archived_totals(self):
        self.assertIn("modify('-6 days')", PAGE)
        self.assertIn("if (!$isWeek && isset($dailyChart[$date]))", PAGE)
        self.assertIn("$date >= $weeklyChartStartKey && $date < $currentMondayKey", PAGE)
        self.assertIn("SELECT week_start period_start, 1 weekly", PAGE)

    def test_dashboard_queries_do_not_write(self):
        chunk = PAGE.split("    // Archived days are stored in totals;")[1].split("} catch (PDOException")[0]
        self.assertNotIn("DELETE ", chunk)
        self.assertNotIn("INSERT ", chunk)

if __name__ == "__main__":
    unittest.main()

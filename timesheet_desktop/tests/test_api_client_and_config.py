import os
import sys
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "src"))

from timesheet_desktop import config  # noqa: E402
from timesheet_desktop.api_client import ApiError, ApiSession, LaravelTimesheetApi, validate_base_url  # noqa: E402


class ConfigAndApiClientTest(unittest.TestCase):
    def test_default_api_base_url_uses_env_override_or_safe_https_default(self) -> None:
        with patch.dict(os.environ, {}, clear=True):
            self.assertEqual(config.SAFE_DEFAULT_API_BASE_URL, config.default_api_base_url())
            self.assertTrue(config.default_api_base_url().startswith("https://"))

        with patch.dict(os.environ, {"TIMESHEET_API_URL": " https://portal.example.test/ "}):
            self.assertEqual("https://portal.example.test/", config.default_api_base_url())

    def test_validate_base_url_enforces_https_for_remote_hosts_and_allows_localhost_http(self) -> None:
        self.assertEqual("https://hrms.example.com", validate_base_url("https://hrms.example.com/"))
        self.assertEqual("http://localhost:8000", validate_base_url("http://localhost:8000/"))
        self.assertEqual("http://127.0.0.1:8000", validate_base_url("http://127.0.0.1:8000"))
        self.assertEqual("http://[::1]:8000", validate_base_url("http://[::1]:8000/"))

        for invalid in ("http://hrms.example.com", "http://192.168.1.10:8000", "ftp://hrms.example.com", "not-a-url"):
            with self.subTest(url=invalid):
                with self.assertRaises(ApiError):
                    LaravelTimesheetApi(invalid)

    def test_logout_posts_to_logout_endpoint_and_clears_session_even_on_api_error(self) -> None:
        api = LaravelTimesheetApi("https://hrms.example.com")
        api.session = ApiSession(token="tok-123", user={"id": 1}, settings={})

        with patch.object(api, "_request", return_value={"message": "Logged out."}) as req:
            api.logout()
            req.assert_called_once_with("POST", "/api/desktop/logout")
        self.assertIsNone(api.session)

        api.session = ApiSession(token="tok-456", user={"id": 1}, settings={})
        with patch.object(api, "_request", side_effect=ApiError("Network down")):
            with self.assertRaises(ApiError):
                api.logout()
        self.assertIsNone(api.session)


if __name__ == "__main__":
    unittest.main()

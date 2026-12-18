## 3.10.0
- Added Live Connection: signed generic webhooks (`X-AIPS-Signature` HMAC-SHA256) and ntfy.sh preset with WP-Cron delivery queue and 1m/5m/30m retry backoff.
- Added `aips_webhook_endpoints` and `aips_webhook_deliveries` tables, repositories with atomic group sync, and Integrations settings tab.
- Added `AIPS_Daily_Summary_Service` and configurable `aips_daily_summary_time` (default `08:00`).
- Added REST API `aips/v1` endpoints (`/health`, `/events`, `/history`, `/history/{id}`, `/history/{id}/retry`, `/schedules`, `/summary`, `/schedules/{id}/run|pause|resume`).
- Added WordPress Abilities API (`aips/*`) integration for WP MCP Adapter.

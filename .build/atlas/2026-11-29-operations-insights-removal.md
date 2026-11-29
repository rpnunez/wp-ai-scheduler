# 2026-11-29 - Remove unused AIPS_Operations_Insights_Controller

- **Target:** ai-post-scheduler/includes/class-aips-operations-insights-controller.php::AIPS_Operations_Insights_Controller
- **Lens:** sun
- **Context:** Hidden Diagnostics Insights UI plus `admin_post_aips_operations_insights_export`. User-requested dead-code removal in the same style as PR 2433. The controller only wrapped history aggregate queries already used by History tests.
- **Decision:** Delete the controller and template. Remove the hidden submenu, Diagnostics Insights tab, hub flyout section, and helper URL map. Retired `tab=insights` / `tab=operations-insights` fall back to System Info. Keep `AIPS_History_Repository` trend methods.
- **Backward compatibility:** History query methods unchanged. Old Diagnostics tab keys land on `system-info`. Export action and page slug are intentionally gone.
- **Consequence:** Bookmarks to `admin.php?page=aips-operations-insights` no longer register a page. Overlaps PR 2433, which also touched this controller for telemetry flags.
- **Follow-up:** none
- **Tests:** Added `Test_AIPS_Operations_Insights_Removal.php`. Updated `Test_AIPS_Admin_Menu.php` and `Test_AIPS_Diagnostics_Embedded_Templates.php`.

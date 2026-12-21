# Local WordPress visual tests

From scripts/admin-visual run npm ci and npx playwright install chromium. Use Node 22+ and the repository root .env with WP_SITE_URL, WP_ADMIN_USER and WP_ADMIN_PASSWORD. The dev stack must be running.

- Run npm test for both viewport sizes, desktop first.
- Run npm test -- --grep "template wizard" for wizard navigation, editing and cross-page search.
- Run npm test -- --project=phone --grep "shared dialogs" for toolbar, toast and modal checks.

Results and private screenshots go under .artifacts/admin-visual/latest. Set AIPS_VISUAL_RUN to a unique folder name for before/after comparisons. Never publish captures without checking for site data. The tests log in and open forms without saving or triggering generation. Campaign and author detail cases use fixture ID 1. Explicit skips indicate missing data, not passing checks.

The wizard test uses an 8-second action timeout to catch slow clicks. Navigation and filtered HTML requests have separate budgets. Verify that paginated test sites include more than 50 templates. Reported overflows are in CSS pixels. Review the screenshots for clipping and alignment as well.

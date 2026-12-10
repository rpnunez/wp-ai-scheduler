---
name: aips-codex-start
description: Start and verify the prepared AIPS Codex Cloud Docker environment, refresh its managed proxy and CA settings, and configure its private WordPress preview. Use at cloud task startup or after restoring the cloud machine.
---

# AIPS Codex startup

Read the checkout's `AGENTS.md`, `TESTING.md`, and `docs/CODEX_ENVIRONMENT.md`.
This skill applies to the prepared Codex Linux environment, not local development.

1. Inspect the checkout and preserve existing edits. Run commands from the repository root.
2. Discover the current environment's HTTP portal on port **3000** using environment status when available. Set `AIPS_CODEX_PREVIEW_URL` to its exact HTTPS origin in the startup shell. Never invent a preview URL or trust arbitrary request headers. If portal discovery is unavailable, report preview readiness as pending; local checks can continue.
3. Run `bash scripts/codex-environment-start.sh`. Keep the inherited managed proxy, CA, and HTTP-secret placeholder variables. Startup never builds an image or makes an AI call. A missing prepared image requires rerunning installation in environment setup and republishing.
4. If the preview origin was discovered after startup, rerun startup with that value. Verify the portal in a browser: login, AIPS page, assets, AJAX/REST, and redirects. Share only the authenticated portal URL, not cloud localhost.
5. Report WordPress/plugins, PHPUnit prerequisites, preview, and Gemini separately. A configured placeholder does not prove live Gemini works. For the initial setup validation or an explicit generation task, make one short AIPS generation and save it as a **draft**; do not publish or schedule it. Never perform that check automatically on later startups.

Use `make test-session ARGS="tests/Test_A.php tests/Test_B.php"` for PHPUnit, following `TESTING.md`. Services already started by this skill remain running for preview; say so. If this task no longer needs its preview and owns the services, use `make stop`, preserving volumes. Never reset the site or stop the managed daemon.

Do not display `.env`, generated Compose configuration, proxy credentials, or HTTP secret values. Keep operational mechanics in the scripts and the maintained setup guide.

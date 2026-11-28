# Atlas Refactor Skill

Canonical skill definition: [`.agents/skills/atlas-refactor/SKILL.md`](../../../.agents/skills/atlas-refactor/SKILL.md)
Measurement tool: [`.agents/skills/atlas-refactor/resources/atlas-measure.php`](../../../.agents/skills/atlas-refactor/resources/atlas-measure.php)

Read and follow [`.agents/skills/atlas-refactor/SKILL.md`](../../../.agents/skills/atlas-refactor/SKILL.md) without duplicating or diverging from it: choose the mode (`scan`, `refactor`, `scheduled`), run the PR-aware preflight (CLAIMED/CONTESTED sets; open Atlas PR count is advisory except a soft scheduled cap), rank candidates with `php .agents/skills/atlas-refactor/resources/atlas-measure.php --lens=<lens>`, refactor ONE backward-compatible target, verify with `php -l`, `composer lint:repository-boundary`, and `make test-session` per `TESTING.md`, and write a new `.build/atlas/` journal entry.

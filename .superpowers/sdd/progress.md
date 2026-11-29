# SDD progress — atlas-refactor skill upgrades

Branch: atlas/skill-upgrades
Merge-base: 98131a94 (origin/main)

- Scan/propose Phase 0 now runs steps 1–7 (capacity report + journal INDEX / Follow-up boost); scheduled capacity is not a stop condition for those modes.
- Claude summary item 7: journal/INDEX only after tests pass or refactor tests-deferred; scheduled PHPUnit no-op does not journal.

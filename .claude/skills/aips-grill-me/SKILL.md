# Grill Me Skill

Use this skill when a task description leaves real decisions unmade — scope, data model, concurrency, auth, UX, or migration strategy — and getting it wrong would mean rework. It replaces guessing (or silently picking defaults) with a short, targeted interview before any code is written.

Inspired by Google Antigravity's `/grill-me` command.

## When to use

- The request is underspecified ("add rate limiting", "support bulk retries") and several reasonable implementations exist.
- A design trade-off needs a decision the codebase can't answer on its own (caching strategy, storage shape, concurrency model, auth boundary, backward-compat requirements).
- A risky refactor or migration where assumptions about compatibility, rollout, or data migration should be confirmed up front.
- You want to stress-test your own plan for gaps before implementing it.

Skip it when the task is fully specified, is a small bug fix, or the answer is already in the code/docs/`AGENTS.md` — don't interview for things you can discover yourself.

## Required workflow

1. **Explore before asking.** Read the relevant code, `AGENTS.md`, `CLAUDE.md`, and any related skill/agent docs first. Never ask a question the codebase already answers (e.g. don't ask "what's your DB layer" when `AIPS_DB_Manager` is right there).
2. **Ask one question at a time.** Don't dump a questionnaire. Each question should be answerable in one line, and each answer should shape the next question.
3. **Always recommend an answer.** For every question, propose the option you'd pick by default, marked `(Recommended)`, and explain the trade-off in one sentence. Give the user an easy way to just accept it (via `AskUserQuestion` options, or by saying "default: X" if asking in plain text).
4. **Stop when both sides agree.** End the interview once there are no more open questions that would change the implementation — not when you've exhausted every conceivable question. Over-interviewing is as bad as under-specifying.
5. **Summarize before building.** Restate the agreed scope and decisions in a few bullets so the user can catch a misunderstanding before implementation starts, then proceed (or hand off to `feature-slicer` / the relevant skill if the work is large enough to slice).

## Guardrails

- This skill changes *how requirements are gathered*, not what you're allowed to do — normal repo guardrails (layer separation, DB migration process, AJAX registry, testing policy) still apply once you start implementing.
- Prefer `AskUserQuestion` for the actual interview turns so answers are structured and easy to pick from.
- If the user has already answered a question elsewhere in the conversation, don't re-ask it.
- Don't use this as a stalling tactic — if you can derive an answer from the code or docs, derive it; only ask about things only the user can decide.

## Pairing with planning

For larger or riskier work, run the interview first, then hand the agreed scope to a plan (e.g. the built-in `Plan`/`ExitPlanMode` flow, or `feature-slicer` for multi-slice features) before touching code. Nothing should be edited until the plan born from the interview is approved.

## Useful references

- `AGENTS.md`
- `.claude/skills/feature-slicing/SKILL.md` — slice the agreed scope once requirements are settled

---
name: aips-grill-me
description: Interview the user one question at a time, each with a recommended default, to settle real design decisions before implementing an underspecified wp-ai-scheduler task. Use when a request is underspecified, involves a design trade-off, or is a risky refactor/migration where getting scope wrong would mean rework.
---

# Grill Me Skill

Use this skill to turn an underspecified request into an agreed, implementable scope before writing any code in `wp-ai-scheduler`. Read `AGENTS.md` first — never ask a question the codebase or its docs already answer.

## Scope
- Requirements-gathering interviews for underspecified features, design trade-offs, and risky refactors or migrations.
- Not a replacement for `feature-slicing` (slicing the agreed scope) or the repo's architectural conventions, which still apply once implementation starts.

## Required Workflow
1. **Explore Before Asking**
   - Read the relevant code, `AGENTS.md`, `CLAUDE.md`, and any related skill/agent docs first.
   - Never ask a question the codebase, `AGENTS.md`, or `TESTING.md` already answers.
2. **Ask One Question At A Time**
   - Don't dump a questionnaire; each question should be answerable in one line.
   - Each answer should shape the next question — follow the thread instead of asking from a fixed script.
3. **Always Propose A Recommended Default**
   - For every question, propose the option you'd pick by default, marked `(Recommended)`, with a one-sentence trade-off.
   - Prefer `AskUserQuestion` so accepting the recommended option is the easy, structured choice.
4. **Stop Once Scope Is Agreed**
   - End the interview once no open question would change the implementation — not when every conceivable question has been asked.
   - If the user already answered something earlier in the conversation, don't re-ask it.
5. **Summarize, Then Proceed**
   - Restate the agreed scope and decisions in a few bullets so the user can catch a misunderstanding before implementation starts.
   - Hand off to `.agents/skills/feature-slicing/SKILL.md` when the agreed scope is large enough to need vertical slices; otherwise continue directly into implementation under the repo's normal layer-separation and testing rules.

## Guardrails
- This skill changes how requirements are gathered, not what's allowed during implementation — layer separation, the DB migration process, AJAX registry routing, and the testing policy all still apply once building starts.
- Don't use this as a stalling tactic: derive an answer from the code or docs whenever you can, and only ask about things only the user can decide.
- Don't edit any code during the interview itself; the interview ends before implementation begins.

## Useful References
- `AGENTS.md`
- `.agents/skills/feature-slicing/SKILL.md` — slice the agreed scope once requirements are settled

# Agent instructions for aether-listings-management

This file is the single source of agent instructions for this repository. Claude Code, Cursor and Codex all read it directly; there is no `CLAUDE.md`, because Claude Code reads `AGENTS.md` only when `CLAUDE.md` is absent. Put instructions here, never in a `CLAUDE.md`.

Everything above the generated section belongs to this repository and is edited here. The generated section is written by the sync from `UAMS-Web/uams-claude-skills`, once this repository is onboarded to it; edit the shared skills and rules there. Until then there is no generated section, and the sync inserts one after this introduction.

<!-- uams-claude-skills:begin -->
## Shared skills and rules

The files listed here are synced from [UAMS-Web/uams-claude-skills](https://github.com/UAMS-Web/uams-claude-skills) (`shared/`) and are edited there, never here; a sync pull request brings changes into this repository. This section is generated; everything outside it belongs to this repository.

Each rule below is a standing instruction for every task in this repository. Its full text is delivered three times: `.claude/rules/<name>.md`, which Claude Code loads in every session; `.cursor/rules/<name>.mdc`, which Cursor always applies; and the skill `.agents/skills/rule-<name>/`, which Codex selects by its description. Before work a rule governs, read its full text. Skills are in `.claude/skills/` and, as the same files, in `.agents/skills/`, and load when their description matches the task.

Profiles for this repository: core, php, pest, laravel, laravel-package, statamic, statamic-package, tests, quality.

### Contributing

Follow [`CONTRIBUTING.md`](CONTRIBUTING.md) for the issue-to-merge path: a branch from `main` linked to the issue and a pull request to `main`. It also maps each branch to the environment its pull request's test plan is run on. Start each pull request body from [`.github/pull_request_template.md`](.github/pull_request_template.md).

### Rules

- `adversarial-review`: Adversarially verify before it reaches anyone else. Full text: [`.claude/rules/adversarial-review.md`](.claude/rules/adversarial-review.md).
- `american-english-prose`: American English for prose, and a dictionary entry that overrides it needs a stated reason. Full text: [`.claude/rules/american-english-prose.md`](.claude/rules/american-english-prose.md).
- `an-empty-result-is-not-evidence`: A result is not evidence until the instrument has been shown to tell the two answers apart. Full text: [`.claude/rules/an-empty-result-is-not-evidence.md`](.claude/rules/an-empty-result-is-not-evidence.md).
- `closing-a-ticket`: Finish a ticket where it is visible, not just where it builds. Full text: [`.claude/rules/closing-a-ticket.md`](.claude/rules/closing-a-ticket.md).
- `coordination-plumbing-stays-out-of-artifacts`: Keep session-coordination plumbing out of GitHub artifacts and documentation. Full text: [`.claude/rules/coordination-plumbing-stays-out-of-artifacts.md`](.claude/rules/coordination-plumbing-stays-out-of-artifacts.md).
- `cutting-releases`: Cut a release each business day at 10:00 Central when there is unreleased work. Full text: [`.claude/rules/cutting-releases.md`](.claude/rules/cutting-releases.md).
- `design-decision-forks`: Presenting design-decision forks (lead with a compare/contrast). Full text: [`.claude/rules/design-decision-forks.md`](.claude/rules/design-decision-forks.md).
- `filing-defects-across-repos`: File a defect in the repository that owns it, and claim it first when a race is likely. Full text: [`.claude/rules/filing-defects-across-repos.md`](.claude/rules/filing-defects-across-repos.md).
- `github-api-budget`: Spend the REST quota to preserve the GraphQL one. Full text: [`.claude/rules/github-api-budget.md`](.claude/rules/github-api-budget.md).
- `host-only-behavior-needs-a-host-run`: Behavior only the host app exercises needs a host-app run before the PR is ready. Full text: [`.claude/rules/host-only-behavior-needs-a-host-run.md`](.claude/rules/host-only-behavior-needs-a-host-run.md).
- `impersonal-voice-in-github-artifacts`: Write GitHub artifacts in an impersonal voice. Full text: [`.claude/rules/impersonal-voice-in-github-artifacts.md`](.claude/rules/impersonal-voice-in-github-artifacts.md).
- `long-running-commands`: Bound every long-running command, and resolve what you kill. Full text: [`.claude/rules/long-running-commands.md`](.claude/rules/long-running-commands.md).
- `measurement-parity`: Mirror the *job*, not the command, before comparing to a baseline. Full text: [`.claude/rules/measurement-parity.md`](.claude/rules/measurement-parity.md).
- `no-em-dashes`: No em dashes in prose, docs, comments, or strings. Full text: [`.claude/rules/no-em-dashes.md`](.claude/rules/no-em-dashes.md).
- `no-emoji-in-durable-records`: No emoji in durable records. Full text: [`.claude/rules/no-emoji-in-durable-records.md`](.claude/rules/no-emoji-in-durable-records.md).
- `pre-merge-check`: Re-verify at the merge, not only at the build. Full text: [`.claude/rules/pre-merge-check.md`](.claude/rules/pre-merge-check.md).
- `pre-push-check`: Run the fast local checks before every push. Full text: [`.claude/rules/pre-push-check.md`](.claude/rules/pre-push-check.md).
- `reading-exit-status`: Read the result, not the exit code. Full text: [`.claude/rules/reading-exit-status.md`](.claude/rules/reading-exit-status.md).
- `supported-platforms`: MacOS and Windows are both supported; name the platform, write paths repo-relative. Full text: [`.claude/rules/supported-platforms.md`](.claude/rules/supported-platforms.md).
- `sync-pr-branch`: Sync every PR branch from `origin/main` before the gating run. Full text: [`.claude/rules/sync-pr-branch.md`](.claude/rules/sync-pr-branch.md).
- `verify-claims-before-a-third-party-post`: Verify every claim three independent ways before a post to a third-party tracker. Full text: [`.claude/rules/verify-claims-before-a-third-party-post.md`](.claude/rules/verify-claims-before-a-third-party-post.md).
- `worktrees`: Work from stable, pre-bootstrapped worktree slots (branch work never happens in the primary checkout). Full text: [`.claude/rules/worktrees.md`](.claude/rules/worktrees.md).

Skills: [`code-quality`](.claude/skills/code-quality/SKILL.md), [`decision-log`](.claude/skills/decision-log/SKILL.md), [`evidence-behind-rules`](.claude/skills/evidence-behind-rules/SKILL.md), [`github-wiki`](.claude/skills/github-wiki/SKILL.md), [`host-app-tests`](.claude/skills/host-app-tests/SKILL.md), [`laravel-best-practices`](.claude/skills/laravel-best-practices/SKILL.md), [`managing-linked-stacks`](.claude/skills/managing-linked-stacks/SKILL.md), [`marketplace-review`](.claude/skills/marketplace-review/SKILL.md), [`pcov-setup`](.claude/skills/pcov-setup/SKILL.md), [`pest-testing`](.claude/skills/pest-testing/SKILL.md), [`php-coding-standards`](.claude/skills/php-coding-standards/SKILL.md), [`php-documentation`](.claude/skills/php-documentation/SKILL.md), [`phpunit-to-pest`](.claude/skills/phpunit-to-pest/SKILL.md), [`repository-settings`](.claude/skills/repository-settings/SKILL.md), [`security-audit`](.claude/skills/security-audit/SKILL.md), [`spell-check`](.claude/skills/spell-check/SKILL.md), [`statamic-addon-lifecycle`](.claude/skills/statamic-addon-lifecycle/SKILL.md), [`statamic-conventions`](.claude/skills/statamic-conventions/SKILL.md), [`statamic-package-conventions`](.claude/skills/statamic-package-conventions/SKILL.md), [`synced-files`](.claude/skills/synced-files/SKILL.md), [`testing-statamic-cp-components`](.claude/skills/testing-statamic-cp-components/SKILL.md), [`tests`](.claude/skills/tests/SKILL.md), [`update-dependencies-ticket`](.claude/skills/update-dependencies-ticket/SKILL.md), [`upstream-patch-lifecycle`](.claude/skills/upstream-patch-lifecycle/SKILL.md), [`writing-comments`](.claude/skills/writing-comments/SKILL.md), [`writing-commits`](.claude/skills/writing-commits/SKILL.md), [`writing-issues`](.claude/skills/writing-issues/SKILL.md), [`writing-pull-requests`](.claude/skills/writing-pull-requests/SKILL.md), [`writing-release-notes`](.claude/skills/writing-release-notes/SKILL.md).
<!-- uams-claude-skills:end -->

## About this repository

A Statamic add-on (`uams-web/aether-listings-management`, namespace `UAMSWeb\Aether\People\ListingsManagement`). It syncs Google Business Profile listings (the add-on is called ListingsManagement); its namespace nests inside `aether-people`'s `UAMSWeb\Aether\People\` prefix, so `src/` holds only this add-on's tree and `aether-people` keeps no `src/ListingsManagement` directory. It is a Composer library with no `artisan`, `.env`, database or front end of its own; a host application boots it through `extra.laravel.providers`. The `statamic-package-conventions` skill covers what that changes.

### Commands

- `composer install`: installs dependencies and applies the fifteen `pestphp/pest-plugin-mutate` patches that the shared `uams-web/patches-pest-plugin-mutate` package ships (temporary, Windows-safe mutation testing), listed by `vendor/` path in the root `patches.json`; see `upstream-patch-lifecycle`.
- `composer ci`: the gate, run in cost order and stopping at the first failure: the repository guards, `test:mutate-ignore`, `test:parallel-safe`, `test:symbols` (duplicated global test symbols), `test:patches-registered` (every patch a locked `patches-*` package declares is in `patches.lock.json`), `test:pint`, `test:refactor` (Rector dry run), `stan` (Larastan), `test` (Pest `Unit` and `Integration`, run in parallel through the bundled paratest; `composer test:serial` runs the same suites in one process, which is the first thing to try when a failure looks order-dependent). GitHub Actions runs the same scripts as separate parallel jobs (`.github/workflows/ci.yml`): the shared chain in `UAMS-Web/uams-ci-workflows`, called at a release tag (the tag moves by a reviewed pull request, which Dependabot may open), plus the jobs the chain does not provide (decision log order, spell check, parallel-safe tests and the compatibility legs); the chain also runs the guard-script and page tests (`vitest`) and checks the committed build (`vite-build`); change a script and its job together. `main` requires three status checks through the repository's ruleset: `CI`, the aggregate job at the end of `ci.yml` that `needs:` every other job in that file, and the two pull-request-body workflows' jobs, `Attribution footer` and `Closing keywords`. Adding, renaming or removing a job in `ci.yml` means changing the `needs:` list of `CI` in the same change, and the `Aggregate needs` job fails when a job is missing from it; the ruleset itself never changes.
- `composer pint` and `composer refactor` apply formatting and the gating Rector profile; `composer refactor:sweep` runs the deliberate sweep profile.
- `npm run build` builds the Control Panel assets (`vite.config.js`, sources in `resources/js` and `resources/css`) into `resources/dist`, which is committed because a Composer install does not run npm; the chain's `Vite build` job fails when it is stale. `@statamic/cms` is a `file:` link into `vendor/statamic/cms`, so run `composer install` before `npm ci`.
- `composer mutate`: Pest mutation testing over `src/`. Read `pcov-setup` before trusting a score.

### Layout and tests

- `src/` holds the add-on (PHP floor `^8.4`, `statamic/cms` `^6.43.2`); `tests/Unit` boots nothing, `tests/Integration` boots a minimal Statamic through Testbench (`tests/TestCase.php`).
- `tests/js/` holds the Control Panel page tests (`npm run test:scripts`, Vitest with jsdom and `@vue/test-utils`), including an axe-core accessibility check of the statistics page. The pages import Statamic's own components, which need the Control Panel, so the tests alias them to the stand-ins in `tests/js/stubs/`; a change to which Statamic component a page uses needs the stand-in changed with it.
- Host-bound tests belong in `tests/Feature/` and are not part of `composer ci` (PHPStan excludes the directory); the `host-only-behavior-needs-a-host-run` rule says when a host run is required, and `docs/DEVELOPMENT.md` is the host setup and the commands to run them.
- `composer test:tia` is Pest's test impact analysis for the inner loop: the first run records a dependency graph (needs PCOV; stored under `~/.pest/tia`, outside the repository), later runs replay unaffected tests from cache. It applies only to a full run, so `--testsuite` or `--filter` bypasses it, and it is never the gate: `composer ci` and CI run the real suite.
- Tests run in parallel workers, so a test must not share mutable state with another: no fixed file paths, cache keys or Stache/form storage directories. Give each worker its own directory (`ParallelTesting::token()` or `uniqid()`) when a test writes files.
- The static-analysis cache lives in `storage/phpstan` (git-ignored).

### Repository skills

- [`github-wiki`](.claude/skills/github-wiki/SKILL.md): planning, writing and publishing the GitHub wiki. It belongs to this repository; the sync leaves it alone.
- [`marketplace-review`](.claude/skills/marketplace-review/SKILL.md): Statamic's own review of an add-on against its [marketplace submission guidelines](https://statamic.com/marketplace/submission-guidelines). It is Statamic's file, kept byte-identical to [the download](https://statamic.com/downloads/marketplace-review/SKILL.md) (policy revision 2026-09-14, SHA-256 `30289fc818f0cdea540c6f054a0024ed9b60c1e6aa4a51cf345909d39461b8c6`), in `.claude/skills/` and in `.agents/skills/`, where the guidelines say to save it. Replace both copies with a fresh download rather than editing either.

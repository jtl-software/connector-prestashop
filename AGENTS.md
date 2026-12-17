# AGENTS.md

Orientation for AI agents working in this repository. Details live in the files linked below; this file only tells you where to look and what not to trip over.

## What this is

PrestaShop module `jtlconnector` that syncs shop data with JTL-Wawi via the `jtl/connector` core framework (**PHP >= 8.3**). Full architecture, request flow and CI overview: [.github/copilot-instructions.md](.github/copilot-instructions.md).

## Read first

- [Definition of Done](#definition-of-done) — lint, types and tests pass, plus one review of the changes, once (no re-run loop). Follow it before calling any task complete.
- [.github/copilot-instructions.md](.github/copilot-instructions.md) — architecture, entry points, build, coding standards.
- [changelog.md](changelog.md) — every fix needs a line under `## unreleased`, format `- CO-XXXX - fix ...`.

@.github/copilot-instructions.md

## Layout

| Path | Contents |
|---|---|
| `jtlconnector.php` | PrestaShop module class (install/configure) |
| `controllers/front/api.php` | HTTP entry point for JTL-Wawi RPC calls |
| `src/Connector.php` | Container wiring, controller registry |
| `src/Controller/` | One controller per JTL entity, all extend `AbstractController` |
| `src/Mapper/PrimaryKeyMapper.php` | Identity mapping in PrestaShop's `jtl_connector_link_*` tables — never drop or migrate them casually |
| `tests/Unit`, `tests/Integration` | PHPUnit tests; PrestaShop classes are stubbed in `tests/Support/PrestaShopStubs.php` |
| `upgrade/install-<version>.php` | Version-keyed module upgrade scripts |
| `lib/` | Composer `vendor-dir` (not `vendor/`); includes the `jtl/connector` core. Do not edit. The release ZIP ships it scoped (vendor namespaces prefixed with `JtlConnectorPrestaVendor\`, see `scoper.inc.php`), so never build vendor class names from strings |

## Commands

```bash
composer install
composer phpcs        # style (src controllers index.php jtlconnector.php)
composer phpcs:fix
composer phpstan      # max level
composer test         # PHPUnit (phpunit.xml)
lib/bin/phpunit -c phpunit.xml --filter <TestName>
```

Binaries are in `lib/bin/`, not `vendor/bin/`. PHPCS does not cover `tests/`.

## Conventions

- **Minimum PHP is 8.3** (`composer.json`, `MINIMUM_PHP_VERSION` checks in `jtlconnector.php`, CI matrix). `jtl/connector` 6 uses typed class constants, which are a parse error on PHP 8.1/8.2. Do not add code or dependencies that need a lower version, and do not reintroduce PHP 8.1/8.2 compatibility workarounds. **Exception:** `jtlconnector.php`, `src/Utils/LegacyLogDir.php` and `upgrade/install-3.0.0.php` must stay parseable on PHP 7.1, because PrestaShop loads the module class (and runs `install()`, which reports the unsupported version) on any PHP version: no newer syntax there (e.g. `catch (\Throwable $e)` keeps its variable).
- `declare(strict_types=1)` everywhere; PHPStan must stay at level max with no errors.
- Match the surrounding code style; run `phpcs` before finishing.
- Add or update a unit test for behaviour changes. A regression test should fail without the fix.
- Attribute types matter to JTL-Wawi: `TranslatableAttribute` defaults to `string` (shows up as Freitext). Set the type explicitly (`TYPE_INT`, `TYPE_BOOL`, ...) when the value is not free text.
- Pull (shop to Wawi) and push (Wawi to shop) are separate code paths; check both when changing shared data.

## Git

- Branches: `ticket/CO-XXXX_short_description`; PRs target `develop`.
- Commit messages: `fix: CO-XXXX ...` / `docs: ...`.
- Pushing a feature branch triggers an auto-created draft PR (`auto-draft-pr.yaml`); check `gh pr list --head <branch>` before creating one manually.
- Do not commit the `*.zip` build artifacts in the repo root or `config/config.json`.

## Definition of Done
Before considering a task complete:

1. **Solve the issue 100%** - Implementation must be fully complete.

2. **Linting, type checking and tests must pass** for the project (use whatever tools the project defines).

3. **One review, once:** spawn one review agent for the uncommitted changes, without a timeout. Tell it in the prompt to write its findings into a file (it creates the file itself; never pipe its stdout to a file). Fix its findings, then finish: no re-run of the review and no further reviewers unless the user asks for them. Only if it fails without a result, run it again.

## Security baseline (JTL Pragmatic Security Cheat Sheet)

Applies to every AI-assisted change in this repository.

### Code generation

- Validate all inputs.
- Prevent common OWASP vulnerabilities (Injection, XSS).
- Never hardcode secrets (passwords, API keys, tokens, client secrets, connection strings with credentials, private keys, certificates, signing and encryption keys, webhook secrets) in code, config, tests, fixtures, examples, documentation, CI workflows, Dockerfiles or IaC. Read them from environment variables or a secret store, and never write them to logs, error messages or API responses.
- Add a brief comment explaining the security decisions made.

### Features and ticket refinement

- When starting a new feature, run an "evil brainstorming" first: act like a malicious hacker, name the 3 easiest practical exploits, and derive 3 acceptance criteria for the ticket.
- Every ticket for a feature touching Auth, Payments or APIs carries at least one security requirement.

### Review before the human PR review

Review the diff for: (1) missing authentication or authorization checks, including missing ownership or tenant checks (IDOR), (2) injection (SQL/NoSQL, OS command, path traversal) and Cross-Site Scripting, (3) hardcoded secrets (passwords, API keys, tokens, client secrets, connection strings with credentials, private keys, certificates, signing and encryption keys, webhook secrets) in code, config, tests, fixtures, documentation, CI workflows, Dockerfiles, IaC and committed `.env` files, plus secrets or personal data written to logs, error messages or API responses, (4) missing input validation. Fix every finding.

### Definition of Done

- Secrets: no secret of any kind (passwords, API keys, tokens, private keys, connection strings with credentials) committed, including tests, fixtures, examples and CI config; secrets do not appear in logs; secret scanning is green.
- AI security review of the diff (see above) has been run.
- All user input (frontend, client, API payload) is validated.
- A new internet-facing API is reported to the Security Team.

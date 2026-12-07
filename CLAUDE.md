# CLAUDE.md

## Definition of Done - Review Process
When working on code in a project, the following review process is MANDATORY before considering and task complete:

1.**Solve the issue 100%** - Implementation must be fully complete

2. **Copilot Review Agent (x2):**
    - Spawn a copilot review agent to review the current uncommitted changes. Let it provde a honest review. NEVER pipe output to a file - instead, TELL it with the prompt to output its FINDINGS in a file. It will create that file itself. Do NOT ignore its output. If it has findings, fix them All, even if they seems unrelated to your changes. Only re-run once fixes are applied. Only passes when there are zero findings.
    - Spawn a second copilot review agent to verify the issue itself is solved (if a GitHub issue was given). The copilot review agent CAN access GitHub.

3. **Claude Review Agent (x2):**
    - Spawn a claude review agent to review the uncommitted code. Same rules as above . it must have zero complaints.
    - Spawn a second claude review agent to verify the issue-state is resolved (if a GitHub issue was given).

4. **Linting, type checking and tests must pass** for the project (use whatever tools the project defines).

### Review Rules

- Reviewers are NOT to be given a timeout. They take as long as they take.
- If a reviewer errors out (e.g. "out of tokens), killed, or any other error), it does NOT count as approved. Re-run it.
- CRITICAL: Never pipe reviewer stdout to a file. Put the instruction to write findings to a log file WITHIN the review propmt itself.
- You may ONLY re-run a reviewer AFTER you have fixed what it told you to fix.


This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

@.github/copilot-instructions.md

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

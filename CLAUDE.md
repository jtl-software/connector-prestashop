# CLAUDE.md

## Definition of Done
Before considering a task complete:

1. **Solve the issue 100%** - Implementation must be fully complete.

2. **Linting, type checking and tests must pass** for the project (use whatever tools the project defines).

3. **One review, once:** spawn one review agent for the uncommitted changes, without a timeout. Tell it in the prompt to write its findings into a file (it creates the file itself; never pipe its stdout to a file). Fix its findings, then finish: no re-run of the review and no further reviewers unless the user asks for them. Only if it fails without a result, run it again.


This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

@.github/copilot-instructions.md

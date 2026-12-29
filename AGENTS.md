# AI Agent Instructions

## Architecture document workflow

- Before making any code, configuration, test, or documentation changes, read the repository's `.architecture` file in full and use it as the source of project-level architecture context.
- After making changes, update `.architecture` in the same task so it accurately reflects the resulting implementation, including new files, integrations, routes, hooks, settings, storage, and behavior where relevant.
- If a change does not alter architecture, still make a focused `.architecture` update that clarifies the affected feature's current behavior or boundary. Do not leave the architecture document stale or skip the post-change update.
- Keep `.architecture` factual and consistent with the code. Do not document intended behavior as implemented behavior unless verified.
- If `.architecture` is unavailable or cannot be read or updated, stop before editing implementation files and explain the blocker.

## General project guidance

- Preserve existing user changes and keep modifications focused on the requested task.
- Follow the patterns and compatibility constraints documented in `.architecture`.
- Validate changed PHP files with `php -l` when available, and run relevant tests or checks.
- Report validation limitations and any remaining issues clearly.

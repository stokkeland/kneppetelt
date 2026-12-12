# Kneppetelt: Planning Documents

These documents are the design plan for Kneppetelt, written before any code. They turn the
requirements in the top-level `README.md` into a proposed architecture, data model and
build order. Where the README left a question open, the plan proposes an answer and lists it
in [09-open-questions.md](09-open-questions.md) for confirmation.

| # | Document | What it covers |
|---|----------|----------------|
| 01 | [Overview and goals](01-overview-and-goals.md) | Scope, user types, guiding principles, terminology |
| 02 | [Architecture](02-architecture.md) | Tech stack, directory layout, request flow, module system, web-root protection |
| 03 | [Data model](03-data-model.md) | Entities, relationships, ER diagram |
| 04 | [Authentication and authorization](04-auth-and-access.md) | Login providers, MFA, roles, permission matrix |
| 05 | [Sharing and receiving](05-sharing-and-receiving.md) | Spaces, quotas, classification, links, uploads, virus scanning, limits, URLs, email |
| 06 | [Security and cryptography](06-security.md) | Post-quantum position, crypto choices, threat model |
| 07 | [Operations](07-operations.md) | Install, config, upgrade/migrate, CLI, cron, logging |
| 08 | [Roadmap](08-roadmap.md) | Phased build plan and milestones |
| 09 | [Decisions and open questions](09-open-questions.md) | Decision log (round 1) and remaining questions |

Diagrams use [Mermaid](https://mermaid.js.org/), which GitHub and VS Code render natively.

Once a decision here is confirmed and built, the permanent version moves to `docs/` (admin
guide, Entra setup guide, and so on). These planning files then serve as the design record.

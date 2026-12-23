# MatHub

Self-hosted site for one teacher: classes/materials, assignments (exams, classwork, homework), marking, and a Claude grading helper (MCP). PHP 8.2 backend (no framework, file storage, no DB) + React/Ant Design SPA in `frontend/`.

**Start here: [docs/CODEBASE.md](docs/CODEBASE.md)** — indexed map of the whole codebase (routing, data layout, API, assignments model, MCP, frontend, security invariants, recipes).

Quick rules:
- Run `composer dump-autoload` after adding PHP classes in `src/` (classmap autoload).
- Rebuild the SPA with `cd frontend && npm run build` (output is git-ignored).
- Keep `/mcp` and `/oauth` sessionless and free of student-record code; verify with `php tests/mcp_isolation.php`.
- Teacher API code in `src/routes/newadmin.php` goes through `Storage`/`Exams`/`Spr`/`Auth` only, never raw file access.
- New SPA UI text needs a Czech entry in `frontend/src/cs.ts`.

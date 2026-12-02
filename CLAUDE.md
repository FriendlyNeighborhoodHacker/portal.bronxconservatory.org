See ALL FILES in the docs/ directory.

Local dev quickstart:
- Load schema.sql (top level) into MySQL db `bronx_music_conservatory` (config in www/config.local.php)
- Run: php -S localhost:8080 -t www   (sign in: brian.rosenthal@gmail.com / lilly)
- Tests: php unit-tests/tools/phpunit.phar -c unit-tests/phpunit.xml
- Migrations: Admin > Migrations in the portal (tracked in schema_migrations; files in db_migrations/ at the
  top level, outside the web root — the page is enabled only where MIGRATIONS_DIR is set in config.local.php)
- Server logs: Admin > Maintenance > Server Logs (paths configurable via ADMIN_LOG_FILES in config.local.php)
- API and MCP server: docs/api-spec.md. Endpoints are www/api/<area>/<verb_noun>.php, one per operation, each listed in
  www/api/_lib/registry.php (a unit test keeps the two in step); www/mcp/index.php offers them to AI agents as tools.
  Tokens are made on My Profile > API Access.
- Discord engineer agent for this repo: agent/ plus docs/engineer-agent.md. The shared bridge, the preview-host scheme and the IT agent live in the sibling repository it-agents (its docs/swe-bridge.md is the overview).

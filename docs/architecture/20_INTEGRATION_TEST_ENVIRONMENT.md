# P4 Integration Test Environment

> **NON-NORMATIVE.** Đây là test-environment evidence. Nếu mâu thuẫn với
> `docs/constitution/NHK_V3_CONSTITUTION.md`, Hiến pháp kiểm soát.

Integration tests use the isolated NHK V3 TEST RUNTIME identity:
environment `staging`, database `nhk_v3_test`, site/home URL
`http://nhk-v3-test.local` and runtime identity `nhk-v3`. The staging marker
preserves staging-specific Governance guard paths; the WP installation and
database are physically local and separate from Demo. TestDatabaseGuard
verifies all identity fields before destructive setup or cleanup and rejects
the Demo identity, production, unknown runtimes, wrong sites and wrong
databases.

Demo/staging remains a distinct runtime (`staging`, `erourxcg_nhkv3`,
`https://demo.1945.vn`, `nhk-v3`). It is not a PHPUnit database and must never
be used for destructive tests, DOWN migrations, DROP, TRUNCATE or reset.

`nhk_v3` is the development database: only non-destructive checks and UP
migrations are permitted. `nhk_v3_test` is authorized only when the entire
local TEST tuple above matches; its name alone does not authorize access.

Run unit tests with `composer test`. Run DB integration with
`NHK_WP_TEST_PATH=public composer test`; the runtime guard must verify the full
identity before any mutation. Migration DOWN/reset remains test-only and is
permitted only after the same exact identity check.

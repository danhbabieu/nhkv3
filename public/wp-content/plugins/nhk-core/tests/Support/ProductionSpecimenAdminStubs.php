<?php
declare(strict_types=1);

define('WP_ENVIRONMENT_TYPE', 'production');
define('NHK_SEMANTIC_WRITE_POLICY', 'read_only');
define('NHK_PRODUCTION_ADMIN_SPECIMEN_CREATION', true);
define('NHK_PRODUCTION_ADMIN_SPECIMEN_OPERATOR_IDS', [10]);
$GLOBALS['nhk_test_admin_id'] = 10;
$_SERVER['REQUEST_METHOD'] = 'POST';

require_once __DIR__ . '/GovernanceAdminUnitStubs.php';
$GLOBALS['nhk_test_caps'] = array_fill_keys([
    'manage_options', 'nhk_internal_content_operations', 'nhk_ingest_articles', 'nhk_create_proposals',
    'nhk_submit_proposals', 'nhk_approve_proposals', 'nhk_apply_proposals',
], true);

function is_admin(): bool { return true; }
function untrailingslashit(string $value): string { return rtrim($value, '/'); }
function home_url(string $path): string { return 'https://nhakho.vn' . $path; }
function site_url(string $path): string { return 'https://nhakho.vn' . $path; }
function get_current_user_id(): int { return $GLOBALS['nhk_test_admin_id']; }

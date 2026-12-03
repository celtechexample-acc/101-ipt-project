<?php
declare(strict_types=1);

$db->exec("
    CREATE TABLE IF NOT EXISTS trash_deletion_audit (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        module TEXT NOT NULL CHECK (module IN (
            'announcements', 'principal_reviews', 'teacher_requests', 'officer_requests'
        )),
        record_id TEXT NOT NULL,
        deleted_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
        snapshot_json TEXT NOT NULL,
        deleted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )
");
$db->exec('CREATE INDEX IF NOT EXISTS trash_audit_module_deleted ON trash_deletion_audit(module, deleted_at DESC)');

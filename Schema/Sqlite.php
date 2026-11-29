<?php

namespace Kanboard\Plugin\Primer\Schema;

const VERSION = 2;

function version_1($pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS primer_docs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_id INTEGER NULL REFERENCES projects(id) ON DELETE CASCADE,
        title VARCHAR(255) NOT NULL,
        description TEXT NOT NULL,
        kind VARCHAR(16) NOT NULL,
        owner_id INTEGER NULL,
        tier VARCHAR(16) NOT NULL,
        replaces_id INTEGER NULL,
        valid_from INTEGER NOT NULL,
        valid_until INTEGER NULL,
        invalidated_by INTEGER NULL,
        invalidated_reason TEXT NULL,
        current_revision INTEGER NOT NULL,
        position INTEGER NOT NULL DEFAULT 0,
        creator_id INTEGER NOT NULL,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL,
        is_removed INTEGER NOT NULL DEFAULT 0,
        removed_at INTEGER NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS primer_docs_project_idx ON primer_docs(project_id)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS primer_revisions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        doc_id INTEGER NOT NULL REFERENCES primer_docs(id) ON DELETE CASCADE,
        number INTEGER NOT NULL,
        body TEXT NOT NULL,
        hash CHAR(64) NOT NULL,
        creator_id INTEGER NOT NULL,
        created_at INTEGER NOT NULL
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS primer_revisions_doc_number_idx ON primer_revisions(doc_id, number)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS primer_attachments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        doc_id INTEGER NOT NULL REFERENCES primer_docs(id) ON DELETE CASCADE,
        scope_type VARCHAR(16) NOT NULL,
        scope_id VARCHAR(255) NULL,
        created_by INTEGER NOT NULL,
        created_at INTEGER NOT NULL,
        removed_at INTEGER NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS primer_attachments_doc_idx ON primer_attachments(doc_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS primer_attachments_scope_idx ON primer_attachments(scope_type, scope_id)');

    $pdo->exec('CREATE VIRTUAL TABLE IF NOT EXISTS primer_fts USING fts5(doc_id UNINDEXED, body)');
    $pdo->exec('CREATE TRIGGER IF NOT EXISTS primer_revisions_fts_insert AFTER INSERT ON primer_revisions BEGIN
        INSERT INTO primer_fts (rowid, doc_id, body) VALUES (NEW.id, NEW.doc_id, NEW.body);
    END');
    $pdo->exec('CREATE TRIGGER IF NOT EXISTS primer_revisions_fts_update AFTER UPDATE ON primer_revisions BEGIN
        DELETE FROM primer_fts WHERE rowid = OLD.id;
        INSERT INTO primer_fts (rowid, doc_id, body) VALUES (NEW.id, NEW.doc_id, NEW.body);
    END');
    $pdo->exec('CREATE TRIGGER IF NOT EXISTS primer_revisions_fts_delete AFTER DELETE ON primer_revisions BEGIN
        DELETE FROM primer_fts WHERE rowid = OLD.id;
    END');
}

function version_2($pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS primer_deliveries (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
        swimlane_id INTEGER NULL,
        task_id INTEGER NULL,
        user_id INTEGER NOT NULL,
        as_of BIGINT NULL,
        budget INTEGER NOT NULL,
        tokens_estimate INTEGER NOT NULL,
        markdown_hash CHAR(64) NOT NULL,
        markdown_bytes INTEGER NOT NULL,
        outcome VARCHAR(16) NOT NULL,
        overflow_needed INTEGER NULL,
        overflow_usable INTEGER NULL,
        count INTEGER NOT NULL DEFAULT 1,
        duration_ms INTEGER NOT NULL,
        first_seen BIGINT NOT NULL,
        last_seen BIGINT NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS primer_deliveries_project_seen_idx ON primer_deliveries(project_id, last_seen)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS primer_deliveries_task_seen_idx ON primer_deliveries(task_id, last_seen)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS primer_deliveries_user_project_seen_idx ON primer_deliveries(user_id, project_id, last_seen)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS primer_deliveries_seen_idx ON primer_deliveries(last_seen)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS primer_delivery_items (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        delivery_id INTEGER NOT NULL REFERENCES primer_deliveries(id) ON DELETE CASCADE,
        position INTEGER NOT NULL,
        kind VARCHAR(16) NOT NULL,
        doc_id INTEGER NULL,
        revision INTEGER NULL,
        provider_id VARCHAR(64) NULL,
        section_hash CHAR(64) NULL,
        tier VARCHAR(16) NOT NULL,
        layer VARCHAR(16) NOT NULL,
        included INTEGER NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS primer_delivery_items_delivery_idx ON primer_delivery_items(delivery_id)');
}

<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Pandora\Support\Concerns\ResolvesPandoraSchema;

/**
 * Name the pgvector index after the prefixed table, on PostgreSQL only.
 *
 * The migration that adds the native vector column (000023) creates its HNSW
 * index under the literal name `pandora_embeddings_vec_idx`, whatever
 * `pandora.database.table_prefix` says. Index names are schema-wide in
 * PostgreSQL, so a second installation with a different prefix in the same
 * schema found the name taken, `create index if not exists` did nothing, and
 * it ran without vector acceleration -- silently.
 *
 * 000023 has shipped and is not edited (UpgradeTest refuses that, for good
 * reason). This migration repairs the outcome instead:
 *
 *  - default prefix: the derived name IS the literal, so nothing happens;
 *  - the legacy-named index sits on THIS table: renamed to the derived name;
 *  - the vector column exists but this table has no vector index (the name
 *    was taken): the index is created under the derived name.
 *
 * Non-fatal throughout, like 000023: an optional accelerator must never fail
 * an install.
 */
return new class extends Migration
{
    use ResolvesPandoraSchema;

    public const LEGACY_INDEX = 'pandora_embeddings_vec_idx';

    public function up(): void
    {
        $connection = $this->schema()->getConnection();

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        $table = $this->table('embeddings');
        $index = $this->vectorIndex($table);

        if ($index === self::LEGACY_INDEX) {
            return;
        }

        try {
            if ($this->indexOnTable($connection, $table, self::LEGACY_INDEX)) {
                $connection->statement('alter index '.self::LEGACY_INDEX.' rename to '.$index);

                return;
            }

            if ($this->hasVectorColumn($connection, $table)) {
                $connection->statement(
                    "create index if not exists {$index} on {$table} using hnsw (vector_native vector_cosine_ops)",
                );
            }
        } catch (QueryException) {
            // No extension, or an index under the derived name already exists
            // on some other relation. Retrieval falls back as it always has.
        }
    }

    public function down(): void
    {
        // Deliberately nothing. Renaming back to the shared literal is the
        // collision this migration exists to remove, and the index is dropped
        // with the column by 000023's own down().
    }

    /**
     * `<prefix>embeddings_vec_idx`, kept within PostgreSQL's 63-byte
     * identifier limit -- past it the name is truncated silently, and two long
     * prefixes would collide again.
     */
    public function vectorIndex(string $table): string
    {
        $name = $table.'_vec_idx';

        return strlen($name) <= 63 ? $name : substr($table, 0, 50).'_'.substr(sha1($table), 0, 4).'_vec_idx';
    }

    private function indexOnTable(Connection $connection, string $table, string $index): bool
    {
        return $connection->selectOne(
            'select 1 as found from pg_indexes where schemaname = current_schema() and tablename = ? and indexname = ?',
            [$table, $index],
        ) !== null;
    }

    private function hasVectorColumn(Connection $connection, string $table): bool
    {
        return $connection->selectOne(
            'select 1 as found from information_schema.columns where table_schema = current_schema() and table_name = ? and column_name = ?',
            [$table, 'vector_native'],
        ) !== null;
    }
};

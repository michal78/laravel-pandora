<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Pandora\Tests\Support\CiRequirements;

/**
 * The pgvector index follows `table_prefix`.
 *
 * Migration 000023 names it with the literal `pandora_embeddings_vec_idx`, so
 * a second installation with a different prefix in the same PostgreSQL schema
 * found the name taken -- `create index if not exists` then did nothing -- and
 * ran without vector acceleration, silently. 000023 has shipped and is not
 * edited; 000031 renames or creates the index under a prefix-derived name.
 *
 * The naming is asserted directly. The pgvector leg of the matrix migrates
 * with the default prefix only, where old and new names are deliberately
 * identical so existing installs see no change -- so that leg can prove the
 * no-op, and nothing in CI exercises a second prefix against a live server.
 */
function prefixIndexMigration(): Migration
{
    /** @var Migration $migration */
    $migration = require __DIR__.'/../../database/migrations/0001_01_01_000031_name_pandora_embeddings_vector_index_by_prefix.php';

    return $migration;
}

it('keeps the existing index name for the default prefix', function (): void {
    expect(prefixIndexMigration()->vectorIndex('pandora_embeddings'))->toBe('pandora_embeddings_vec_idx');
});

it('derives the index name from a custom prefix', function (): void {
    expect(prefixIndexMigration()->vectorIndex('acme_embeddings'))->toBe('acme_embeddings_vec_idx');
});

it('stays within PostgreSQL\'s identifier limit for a long prefix', function (): void {
    $long = str_repeat('tenant_specific_prefix_', 3).'embeddings';
    $other = str_repeat('tenant_specific_prefix_', 3).'x_embeddings';

    $name = prefixIndexMigration()->vectorIndex($long);

    expect(strlen($name))->toBeLessThanOrEqual(63)
        ->and($name)->not->toBe(prefixIndexMigration()->vectorIndex($other));
});

it('leaves a default-prefix install\'s vector index exactly where it was', function (): void {
    CiRequirements::current()->skipUnless(
        'pgvector',
        DB::connection()->getDriverName() === 'pgsql',
        'pgvector requires PostgreSQL; the CI matrix runs this leg.',
    );

    $found = DB::selectOne(
        'select 1 as found from pg_indexes where schemaname = current_schema() and tablename = ? and indexname = ?',
        ['pandora_embeddings', 'pandora_embeddings_vec_idx'],
    );

    CiRequirements::current()->skipUnless(
        'pgvector',
        $found !== null,
        'The vector extension is not installed on this PostgreSQL server.',
    );

    prefixIndexMigration()->up();

    expect(DB::selectOne(
        'select 1 as found from pg_indexes where schemaname = current_schema() and tablename = ? and indexname = ?',
        ['pandora_embeddings', 'pandora_embeddings_vec_idx'],
    ))->not->toBeNull();
});

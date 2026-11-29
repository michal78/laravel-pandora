<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Pandora\Support\Concerns\ResolvesPandoraSchema;

return new class extends Migration
{
    use ResolvesPandoraSchema;

    /**
     * Per-language variants of a skill.
     *
     * A skill row with a null locale is the default. Rows with the same slug
     * and version and a locale ("da", "en-GB") are translations of it; the
     * skills context provider picks the variant matching the run's locale and
     * falls back to the default. The unique index gains the locale so a
     * translation can sit next to its default.
     */
    public function up(): void
    {
        $this->schema()->table($this->table('skills'), function (Blueprint $table): void {
            $table->string('locale', 16)->nullable()->after('version');
            $table->dropUnique('pandora_skills_slug_version_uq');
            $table->unique(['tenant_id', 'slug', 'version', 'locale'], 'pandora_skills_slug_version_locale_uq');
        });
    }

    public function down(): void
    {
        $this->schema()->table($this->table('skills'), function (Blueprint $table): void {
            $table->dropUnique('pandora_skills_slug_version_locale_uq');
            $table->unique(['tenant_id', 'slug', 'version'], 'pandora_skills_slug_version_uq');
            $table->dropColumn('locale');
        });
    }
};

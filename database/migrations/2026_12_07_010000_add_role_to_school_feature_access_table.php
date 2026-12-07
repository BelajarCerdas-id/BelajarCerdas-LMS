<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'school_feature_access';

    private const OLD_UNIQUE = 'school_feature_access_school_partner_id_feature_key_unique';

    private const NEW_UNIQUE = 'school_feature_access_school_partner_id_feature_key_role_unique';

    private const ROLE_INDEX = 'school_feature_access_school_partner_id_role_index';

    private const PARTNER_INDEX = 'school_feature_access_school_partner_id_index';

    public function up(): void
    {
        if (! Schema::hasColumn(self::TABLE, 'role')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->string('role', 32)->default('*')->after('feature_key');
            });
        }

        // On MySQL the old 2-column unique is the only index backing the
        // school_partner_id FK, so dropping it first fails with errno 1553.
        // Give the FK its own index before touching that unique.
        if (! $this->hasExactIndex(['school_partner_id'])) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index('school_partner_id');
            });
        }

        if ($this->hasIndexNamed(self::OLD_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique(['school_partner_id', 'feature_key']);
            });
        }

        if (! $this->hasIndexNamed(self::NEW_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(['school_partner_id', 'feature_key', 'role']);
            });
        }

        if (! $this->hasIndexNamed(self::ROLE_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index(['school_partner_id', 'role']);
            });
        }
    }

    public function down(): void
    {
        if ($this->hasIndexNamed(self::ROLE_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropIndex(['school_partner_id', 'role']);
            });
        }

        if ($this->hasIndexNamed(self::NEW_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique(['school_partner_id', 'feature_key', 'role']);
            });
        }

        // Role-specific rows are not representable in the pre-role schema: the
        // old unique (school_partner_id, feature_key) allows one row per
        // feature, so keeping them would raise MySQL 1062 on restore.
        if (Schema::hasColumn(self::TABLE, 'role')) {
            DB::table(self::TABLE)
                ->where('role', '!=', '*')
                ->delete();
        }

        if (! $this->hasIndexNamed(self::OLD_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unique(['school_partner_id', 'feature_key']);
            });
        }

        // The restored unique backs the FK again, so the single-column index
        // added in up() is no longer needed.
        if ($this->hasIndexNamed(self::PARTNER_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropIndex(['school_partner_id']);
            });
        }

        if (Schema::hasColumn(self::TABLE, 'role')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropColumn('role');
            });
        }
    }

    /**
     * @return array<int, array{name: string, columns: array, type: string, unique: bool}>
     */
    private function indexes(): array
    {
        return Schema::getIndexes(self::TABLE);
    }

    private function hasIndexNamed(string $name): bool
    {
        foreach ($this->indexes() as $index) {
            if (($index['name'] ?? null) === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an index exists whose columns are exactly the given columns.
     */
    private function hasExactIndex(array $columns): bool
    {
        foreach ($this->indexes() as $index) {
            if (array_values($index['columns'] ?? []) === array_values($columns)) {
                return true;
            }
        }

        return false;
    }
};

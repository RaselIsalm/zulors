<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_locations', function (Blueprint $table) {
            $table->string('code', 16)->primary();
            $table->string('type', 16);
            $table->string('parent_code', 16)->nullable()->index();
            $table->string('name_en', 120);
            $table->string('name_bn', 120);
            $table->index(['type', 'parent_code']);
            $table->foreign('parent_code')->references('code')->on('marketplace_locations')->cascadeOnDelete();
        });

        $locationData = json_decode(
            file_get_contents(database_path('data/bangladesh_marketplace_locations.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        )['data'];

        foreach (array_chunk($locationData, 200) as $chunk) {
            DB::table('marketplace_locations')->insert($chunk);
        }

        Schema::table('products', function (Blueprint $table) {
            $table->string('division_code', 16)->nullable()->index();
            $table->string('district_code', 16)->nullable()->index();
            $table->string('upazila_code', 16)->nullable()->index();
            $table->string('area', 120)->nullable();
            $table->string('area_normalized', 120)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->index(['upazila_code', 'area_normalized'], 'products_marketplace_area_idx');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_marketplace_area_idx');
            $table->dropIndex(['division_code']);
            $table->dropIndex(['district_code']);
            $table->dropIndex(['upazila_code']);
            $table->dropColumn([
                'division_code', 'district_code', 'upazila_code', 'area', 'area_normalized', 'postal_code',
            ]);
        });

        Schema::dropIfExists('marketplace_locations');
    }
};

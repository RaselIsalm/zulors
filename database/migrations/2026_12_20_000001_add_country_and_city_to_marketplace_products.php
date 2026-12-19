<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('country_code', 2)->nullable()->index();
            $table->string('city', 120)->nullable();
        });

        DB::table('products')->select(['id', 'user_id'])->whereNull('country_code')->orderBy('id')->chunkById(500, function ($products): void {
            $countries = DB::table('users')->whereIn('id', $products->pluck('user_id')->unique())
                ->pluck('country', 'id');

            foreach ($products as $product) {
                DB::table('products')->where('id', $product->id)->update([
                    'country_code' => ($countries[$product->user_id] ?? null) ?: 'BD',
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['country_code']);
            $table->dropColumn(['country_code', 'city']);
        });
    }
};

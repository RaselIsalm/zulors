<?php

use App\Database\Configs\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(Table::USERS, function (Blueprint $table): void {
            $table->longText('bio')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();
        $lengthFunction = $driver === 'sqlite' ? 'LENGTH' : 'CHAR_LENGTH';

        if (DB::table(Table::USERS)->whereRaw("{$lengthFunction}(bio) > ?", [255])->exists()) {
            throw new RuntimeException('Cannot restore the 255-character bio column while longer bios exist.');
        }

        Schema::table(Table::USERS, function (Blueprint $table): void {
            $table->string('bio', 255)->default('')->nullable(false)->change();
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paper_positions', function (Blueprint $table) {
            $table->string('entry_reason', 60)->nullable()->after('source');       // why it was opened
            $table->decimal('entry_underlying', 14, 2)->nullable()->after('entry_reason'); // base price at entry
            $table->string('exit_reason', 60)->nullable()->after('entry_underlying');       // why it was closed
            $table->decimal('exit_underlying', 14, 2)->nullable()->after('exit_reason');    // base price at exit
        });
    }

    public function down(): void
    {
        Schema::table('paper_positions', function (Blueprint $table) {
            $table->dropColumn(['entry_reason', 'entry_underlying', 'exit_reason', 'exit_underlying']);
        });
    }
};

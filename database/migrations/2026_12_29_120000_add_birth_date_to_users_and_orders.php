<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->date('birth_date')->nullable());
        Schema::table('orders', fn (Blueprint $table) => $table->date('birth_date')->nullable());
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('birth_date'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('birth_date'));
    }
};

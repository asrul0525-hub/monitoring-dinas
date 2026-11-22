<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 32)->default('viewer')->after('email');
        });

        Schema::table('instansi', function (Blueprint $table) {
            $table->boolean('skip_tls_verify')->default(false)->after('feed_url');
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('instansi', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn('skip_tls_verify');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('website_guard_settings', function (Blueprint $table): void {
            $table->boolean('ddos_enabled')->default(false);
            $table->boolean('ddos_cloudflare_only_before')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('website_guard_settings', function (Blueprint $table): void {
            $table->dropColumn(['ddos_enabled', 'ddos_cloudflare_only_before']);
        });
    }
};

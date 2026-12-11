<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('serial_registry', function (Blueprint $table) {
            if (! Schema::hasColumn('serial_registry', 'paired_at')) {
                $table->dateTime('paired_at')->nullable()->after('owner_user_id')->index();
            }
            if (! Schema::hasColumn('serial_registry', 'paired_by')) {
                $table->foreignId('paired_by')->nullable()->after('paired_at')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('serial_registry', 'station_id')) {
                $table->string('station_id', 32)->nullable()->after('paired_by')->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('serial_registry', function (Blueprint $table) {
            if (Schema::hasColumn('serial_registry', 'paired_by')) {
                $table->dropConstrainedForeignId('paired_by');
            }
            foreach (['paired_at', 'station_id'] as $column) {
                if (Schema::hasColumn('serial_registry', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};

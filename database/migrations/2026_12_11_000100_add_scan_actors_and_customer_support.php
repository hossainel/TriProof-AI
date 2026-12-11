<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'phone')) {
                $table->string('phone', 32)->nullable()->unique()->after('email');
            }
        });

        Schema::table('serial_registry', function (Blueprint $table) {
            if (! Schema::hasColumn('serial_registry', 'owner_user_id')) {
                $table->foreignId('owner_user_id')->nullable()->after('claimed_gps')
                    ->constrained('users')->nullOnDelete();
            }
        });

        Schema::table('scan_logs', function (Blueprint $table) {
            if (! Schema::hasColumn('scan_logs', 'scan_actor_type')) {
                $table->string('scan_actor_type', 32)->default('customer_guest')->after('user_role')->index();
            }
            if (! Schema::hasColumn('scan_logs', 'scanner_user_id')) {
                $table->foreignId('scanner_user_id')->nullable()->after('scan_actor_type')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('scan_logs', 'affects_ownership')) {
                $table->boolean('affects_ownership')->default(true)->after('scanner_user_id')->index();
            }
            if (! Schema::hasColumn('scan_logs', 'station_context')) {
                $table->string('station_context', 32)->nullable()->after('affects_ownership');
            }
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE users MODIFY role ENUM('global_buyer','factory_qa','factory_worker','factory_admin','admin','customer') NOT NULL DEFAULT 'global_buyer'");
            DB::statement("ALTER TABLE scan_logs MODIFY user_role ENUM('global_buyer','factory_qa','factory_worker','factory_admin','admin','customer') NOT NULL");
        } elseif (DB::getDriverName() === 'sqlite') {
            Schema::table('users', function (Blueprint $table) {
                $table->enum('role', ['global_buyer', 'factory_qa', 'factory_worker', 'factory_admin', 'admin', 'customer'])
                    ->default('global_buyer')->change();
            });
            Schema::table('scan_logs', function (Blueprint $table) {
                $table->enum('user_role', ['global_buyer', 'factory_qa', 'factory_worker', 'factory_admin', 'admin', 'customer'])->change();
            });
        }
    }

    public function down(): void
    {
        Schema::table('scan_logs', function (Blueprint $table) {
            if (Schema::hasColumn('scan_logs', 'scanner_user_id')) {
                $table->dropConstrainedForeignId('scanner_user_id');
            }
            foreach (['station_context', 'affects_ownership', 'scan_actor_type'] as $column) {
                if (Schema::hasColumn('scan_logs', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('serial_registry', function (Blueprint $table) {
            if (Schema::hasColumn('serial_registry', 'owner_user_id')) {
                $table->dropConstrainedForeignId('owner_user_id');
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'phone')) {
                $table->dropUnique(['phone']);
                $table->dropColumn('phone');
            }
        });
    }
};

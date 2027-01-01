<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * spatie/laravel-activitylog v5 moved the tracked model changes out of
     * `properties` into a dedicated `attribute_changes` column and dropped the
     * (unused) batch system, so existing rows have to be split.
     */
    public function up(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->json('attribute_changes')->nullable()->after('causer_id');
        });

        DB::table('activity_log')->whereNotNull('properties')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                $properties = json_decode((string) $row->properties, true) ?: [];
                $changes = array_intersect_key($properties, array_flip(['attributes', 'old']));
                $remaining = array_diff_key($properties, array_flip(['attributes', 'old']));

                DB::table('activity_log')->where('id', $row->id)->update([
                    'attribute_changes' => $changes === [] ? null : json_encode($changes),
                    'properties' => $remaining === [] ? null : json_encode($remaining),
                ]);
            }
        });

        Schema::table('activity_log', function (Blueprint $table) {
            $table->dropColumn('batch_uuid');
        });
    }

    public function down(): void
    {
        DB::table('activity_log')->whereNotNull('attribute_changes')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                $changes = json_decode((string) $row->attribute_changes, true) ?: [];
                $properties = json_decode((string) $row->properties, true) ?: [];

                DB::table('activity_log')->where('id', $row->id)->update([
                    'properties' => json_encode(array_merge($properties, $changes)),
                ]);
            }
        });

        Schema::table('activity_log', function (Blueprint $table) {
            $table->uuid('batch_uuid')->nullable()->after('properties');
            $table->dropColumn('attribute_changes');
        });
    }
};

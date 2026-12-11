<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('slug', 255);
            $table->string('image_path', 1024)->nullable();
            $table->unsignedBigInteger('created_by');

            $table->unique('slug', 'events_slug_unique');
            $table->foreign('created_by', 'events_created_by_foreign')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropForeign('events_created_by_foreign');
            $table->dropUnique('events_slug_unique');
            $table->dropColumn(['slug', 'image_path', 'created_by']);
        });
    }
};

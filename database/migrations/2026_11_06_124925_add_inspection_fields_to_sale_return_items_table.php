<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_return_items', function (Blueprint $table) {
            $table->string('inspection_status', 20)
                ->default('PENDING')
                ->after('disposition');

            $table->foreignId('inspected_by')
                ->nullable()
                ->after('inspection_status')
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('inspected_at')
                ->nullable()
                ->after('inspected_by');

            $table->text('inspection_notes')
                ->nullable()
                ->after('inspected_at');

            $table->index(
                ['inspection_status', 'disposition'],
                'sale_return_items_inspection_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('sale_return_items', function (Blueprint $table) {
            $table->dropIndex('sale_return_items_inspection_index');
            $table->dropConstrainedForeignId('inspected_by');
            $table->dropColumn([
                'inspection_status',
                'inspected_at',
                'inspection_notes',
            ]);
        });
    }
};
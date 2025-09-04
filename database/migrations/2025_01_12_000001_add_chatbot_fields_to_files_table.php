<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('files', function (Blueprint $table) {
            $table->boolean('chatbot_indexed')->default(false)->after('deleted_at');
            $table->timestamp('chatbot_indexed_at')->nullable()->after('chatbot_indexed');
            $table->string('content_hash')->nullable()->after('chatbot_indexed_at');
            $table->boolean('chatbot_indexing_enabled')->default(false)->after('content_hash');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('files', function (Blueprint $table) {
            $table->dropColumn([
                'chatbot_indexed',
                'chatbot_indexed_at', 
                'content_hash',
                'chatbot_indexing_enabled'
            ]);
        });
    }
};
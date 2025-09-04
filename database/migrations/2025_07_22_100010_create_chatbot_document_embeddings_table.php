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
        Schema::create('chatbot_document_embeddings', function (Blueprint $table) {
            $table->id();
            $table->string('document_path');
            $table->string('chunk_id')->unique();
            $table->longText('content');
            $table->string('content_hash');
            $table->foreignId('team_id')->nullable()->constrained();
            $table->foreignId('union_id')->nullable()->constrained();
            $table->string('document_type');
            $table->string('access_level');
            $table->json('metadata')->nullable();
            $table->string('qdrant_point_id')->nullable();
            $table->timestamp('embedded_at')->nullable();
            $table->timestamps();
            
            $table->index(['document_path', 'chunk_id']);
            $table->index(['team_id', 'access_level']);
            $table->index(['union_id', 'access_level']);
            $table->index('document_type');
            $table->index('content_hash');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('chatbot_document_embeddings');
    }
};

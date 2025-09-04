<?php

namespace Condoedge\Chatbot\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatbotDocumentEmbedding extends Model
{
    use HasFactory;

    protected $fillable = [
        'document_path',
        'chunk_id',
        'content',
        'content_hash',
        'team_id',
        'union_id',
        'document_type',
        'access_level',
        'metadata',
        'qdrant_point_id',
        'embedded_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'embedded_at' => 'datetime',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function union(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Union::class);
    }
}

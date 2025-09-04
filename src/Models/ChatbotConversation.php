<?php

namespace Condoedge\Chatbot\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChatbotConversation extends Model
{
    use HasFactory;

    protected $fillable = [
        'session_id',
        'user_id',
        'type',
        'context',
        'conversation_history',
        'current_step',
        'metadata',
        'last_activity',
    ];

    protected $casts = [
        'context' => 'array',
        'conversation_history' => 'array',
        'metadata' => 'array',
        'last_activity' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function analytics(): HasMany
    {
        return $this->hasMany(ChatbotAnalytic::class, 'session_id', 'session_id');
    }

    public function scopeByType($query, string $type)
    {
        return $query->where('type', $type);
    }

    public function scopeRecent($query, int $hours = 24)
    {
        return $query->where('last_activity', '>=', now()->subHours($hours));
    }

    public function addMessage(string $role, string $content, array $metadata = []): void
    {
        $history = $this->conversation_history ?? [];
        
        $history[] = [
            'role' => $role,
            'content' => $content,
            'timestamp' => now()->toISOString(),
            'metadata' => $metadata,
        ];

        // Keep conversation history manageable
        $maxMessages = config('chatbot.conversation.max_stored_messages', 50);
        if (count($history) > $maxMessages) {
            $history = array_slice($history, -$maxMessages);
        }

        $this->update([
            'conversation_history' => $history,
            'last_activity' => now(),
        ]);
    }

    public function getMessageCount(): int
    {
        return count($this->conversation_history ?? []);
    }

    public function getTotalTokens(): int
    {
        return $this->analytics()->sum('token_usage') ?: 0;
    }

    public function getTotalCost(): float
    {
        return (float) $this->analytics()->sum('cost') ?: 0.0;
    }
}
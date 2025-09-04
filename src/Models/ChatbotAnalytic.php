<?php

namespace Condoedge\Chatbot\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatbotAnalytic extends Model
{
    use HasFactory;

    protected $fillable = [
        'session_id',
        'user_id',
        'event_type',
        'event_data',
        'response_time_ms',
        'token_usage',
        'cost',
        'tool_used',
        'error_message',
    ];

    protected $casts = [
        'event_data' => 'array',
        'response_time_ms' => 'integer',
        'token_usage' => 'integer',
        'cost' => 'decimal:6',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatbotConversation::class, 'session_id', 'session_id');
    }

    public function scopeByEventType($query, string $eventType)
    {
        return $query->where('event_type', $eventType);
    }

    public function scopeWithErrors($query)
    {
        return $query->whereNotNull('error_message');
    }

    public function scopeByUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function scopeByDateRange($query, $startDate, $endDate)
    {
        return $query->whereBetween('created_at', [$startDate, $endDate]);
    }

    public function scopeWithTool($query, ?string $tool = null)
    {
        if ($tool) {
            return $query->where('tool_used', $tool);
        }
        
        return $query->whereNotNull('tool_used');
    }

    public static function getTotalUsage(int $userId = null, int $days = 30): array
    {
        $query = static::query()->where('created_at', '>=', now()->subDays($days));
        
        if ($userId) {
            $query->where('user_id', $userId);
        }

        return [
            'total_events' => $query->count(),
            'total_tokens' => $query->sum('token_usage'),
            'total_cost' => $query->sum('cost'),
            'avg_response_time' => $query->avg('response_time_ms'),
            'error_count' => $query->whereNotNull('error_message')->count(),
        ];
    }

    public static function getPopularTools(int $days = 30): array
    {
        return static::query()
            ->where('created_at', '>=', now()->subDays($days))
            ->whereNotNull('tool_used')
            ->groupBy('tool_used')
            ->selectRaw('tool_used, COUNT(*) as usage_count')
            ->orderByDesc('usage_count')
            ->pluck('usage_count', 'tool_used')
            ->toArray();
    }
}
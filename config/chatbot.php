<?php

return [
    /*
    |--------------------------------------------------------------------------
    | AI Chatbot Configuration
    |--------------------------------------------------------------------------
    |
    | This configuration file contains the main settings for the AI-powered
    | chatbot system including feature flags and behavior settings.
    |
    */

    'ai_enabled' => env('CHATBOT_AI_ENABLED', true),

    'fallback_enabled' => env('CHATBOT_FALLBACK_ENABLED', true),

    'cache_enabled' => env('CHATBOT_CACHE_ENABLED', true),

    'cache_ttl' => env('CHATBOT_CACHE_TTL', 3600),

    /*
    |--------------------------------------------------------------------------
    | Conversation Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for conversation management and flow control.
    |
    */

    'conversation' => [
        'max_turns' => env('CHATBOT_MAX_TURNS', 20),
        'session_timeout' => env('CHATBOT_SESSION_TIMEOUT', 1800), // 30 minutes
        'max_context_length' => env('CHATBOT_MAX_CONTEXT_LENGTH', 4000),
        'context_window' => env('CHATBOT_CONTEXT_WINDOW', 10), // Number of messages to keep in context
    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for caching search results and AI responses.
    |
    */

    'cache' => [
        'search_ttl' => env('CHATBOT_CACHE_SEARCH_TTL', 300), // 5 minutes for search results
        'response_ttl' => env('CHATBOT_CACHE_RESPONSE_TTL', 600), // 10 minutes for AI responses
        'embedding_ttl' => env('CHATBOT_CACHE_EMBEDDING_TTL', 3600), // 1 hour for embeddings
        'user_context_ttl' => env('CHATBOT_CACHE_USER_CONTEXT_TTL', 1800), // 30 minutes for user context
    ],

    /*
    |--------------------------------------------------------------------------
    | Tool Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for the available tools and their settings.
    |
    */

    'tools' => [
        'enabled' => [
            'odoo_lead' => env('CHATBOT_TOOL_ODOO_LEAD', true),
            'document_search' => env('CHATBOT_TOOL_DOCUMENT_SEARCH', true),
            'general_answer' => env('CHATBOT_TOOL_GENERAL_ANSWER', true),
            'user_management' => env('CHATBOT_TOOL_USER_MANAGEMENT', false),
            'financial_reports' => env('CHATBOT_TOOL_FINANCIAL_REPORTS', false),
        ],
        'timeouts' => [
            'odoo_lead' => env('CHATBOT_TOOL_ODOO_TIMEOUT', 10),
            'document_search' => env('CHATBOT_TOOL_SEARCH_TIMEOUT', 15),
            'general_answer' => env('CHATBOT_TOOL_GENERAL_TIMEOUT', 5),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Security Configuration
    |--------------------------------------------------------------------------
    |
    | Security settings for the AI chatbot system.
    |
    */

    'security' => [
        'max_input_length' => env('CHATBOT_MAX_INPUT_LENGTH', 2000),
        'rate_limit' => env('CHATBOT_RATE_LIMIT', 60), // requests per minute
        'content_filtering' => env('CHATBOT_CONTENT_FILTERING', true),
        'log_conversations' => env('CHATBOT_LOG_CONVERSATIONS', true),
        'sanitize_output' => env('CHATBOT_SANITIZE_OUTPUT', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Performance Configuration
    |--------------------------------------------------------------------------
    |
    | Performance tuning settings for the AI chatbot system.
    |
    */

    'performance' => [
        'async_processing' => env('CHATBOT_ASYNC_PROCESSING', false),
        'queue_connection' => env('CHATBOT_QUEUE_CONNECTION', 'default'),
        'queue_name' => env('CHATBOT_QUEUE_NAME', 'chatbot'),
        'max_concurrent_requests' => env('CHATBOT_MAX_CONCURRENT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Monitoring Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for monitoring and analytics.
    |
    */

    'monitoring' => [
        'enabled' => env('CHATBOT_MONITORING_ENABLED', true),
        'metrics' => [
            'response_time' => true,
            'token_usage' => true,
            'error_rate' => true,
            'user_satisfaction' => true,
            'tool_usage' => true,
        ],
        'log_level' => env('CHATBOT_LOG_LEVEL', 'info'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Localization Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for multi-language support.
    |
    */

    'localization' => [
        'default_locale' => env('CHATBOT_DEFAULT_LOCALE', 'en'),
        'supported_locales' => ['en', 'fr'],
        'auto_detect' => env('CHATBOT_AUTO_DETECT_LOCALE', true),
    ],
];
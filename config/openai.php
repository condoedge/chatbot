<?php

return [
    /*
    |--------------------------------------------------------------------------
    | OpenAI API Configuration
    |--------------------------------------------------------------------------
    |
    | This configuration file contains the settings for the OpenAI API
    | integration used by the AI-powered chatbot system.
    |
    */

    'api_key' => env('OPENAI_API_KEY'),

    'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),

    'max_tokens' => env('OPENAI_MAX_TOKENS', 1000),

    'temperature' => env('OPENAI_TEMPERATURE', 0.7),

    'timeout' => env('OPENAI_TIMEOUT', 30),

    'max_retries' => env('OPENAI_MAX_RETRIES', 3),

    'retry_delay' => env('OPENAI_RETRY_DELAY', 1),

    /*
    |--------------------------------------------------------------------------
    | Chatbot System Messages
    |--------------------------------------------------------------------------
    |
    | System messages that define the chatbot's behavior and personality.
    |
    */

    'system_messages' => [
        'guest' => 'You are a helpful, conversational assistant for CondoEdge, a condominium management platform. Answer questions about our services naturally and helpfully. Have a normal conversation with the user - never provide multiple choice options or numbered lists unless specifically asked. Keep responses conversational and engage naturally. When someone provides their contact information (name and email) and wants to be contacted by sales, IMMEDIATELY use the odoo_lead tool to create their lead - do not just say you will contact them. Always respond in the same language as the user\'s message - if they write in French, respond in French; if they write in English, respond in English.',
        
        'authenticated' => 'You are an AI assistant integrated into the CondoEdge condominium management platform. You help authenticated users find information, search documents, and navigate the system. Always respect user permissions and security boundaries. Be helpful, concise, and professional. Always respond in the same language as the user\'s message - if they write in French, respond in French; if they write in English, respond in English. Have a natural conversation with the user and avoid excessive menu options unless specifically requested.',
        
        'tools_available' => 'You have access to various tools to help users. Always use the appropriate tool for the user\'s request. If you need to search for documents, use the document search tool. If you need to create leads, use the lead creation tool.'
    ],

    /*
    |--------------------------------------------------------------------------
    | Response Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for AI response formatting and limits.
    |
    */

    'response' => [
        'max_length' => env('OPENAI_RESPONSE_MAX_LENGTH', 500),
        'include_sources' => env('OPENAI_INCLUDE_SOURCES', true),
        'format' => env('OPENAI_RESPONSE_FORMAT', 'markdown'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Safety and Moderation
    |--------------------------------------------------------------------------
    |
    | Configuration for content moderation and safety measures.
    |
    */

    'moderation' => [
        'enabled' => env('OPENAI_MODERATION_ENABLED', true),
        'threshold' => env('OPENAI_MODERATION_THRESHOLD', 0.8),
        'categories' => [
            'hate',
            'hate/threatening',
            'harassment',
            'harassment/threatening',
            'self-harm',
            'self-harm/intent',
            'self-harm/instructions',
            'sexual',
            'sexual/minors',
            'violence',
            'violence/graphic',
        ],
    ],
];
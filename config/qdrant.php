<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Qdrant Vector Database Configuration
    |--------------------------------------------------------------------------
    |
    | This configuration file contains the settings for the Qdrant vector
    | database used for semantic search in the AI chatbot system.
    |
    */

    'host' => env('QDRANT_HOST', 'localhost'),

    'port' => env('QDRANT_PORT', 6333),

    'api_key' => env('QDRANT_API_KEY'),

    'timeout' => env('QDRANT_TIMEOUT', 30),

    /*
    |--------------------------------------------------------------------------
    | Collection Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for the Qdrant collection that stores document embeddings.
    |
    */

    'collection' => [
        'name' => env('QDRANT_COLLECTION_NAME', 'condoedge_documents'),
        'size' => env('QDRANT_VECTOR_SIZE', 1536), // OpenAI text-embedding-ada-002 dimensions
        'distance' => env('QDRANT_DISTANCE_METRIC', 'Cosine'),
        'on_disk' => env('QDRANT_ON_DISK', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Search Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for vector search operations.
    |
    */

    'search' => [
        'limit' => env('QDRANT_SEARCH_LIMIT', 10),
        'score_threshold' => env('QDRANT_SCORE_THRESHOLD', 0.7),
        'exact' => env('QDRANT_EXACT_SEARCH', false),
        'ef' => env('QDRANT_EF', 128),
    ],

    /*
    |--------------------------------------------------------------------------
    | Indexing Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for document indexing and embedding generation.
    |
    */

    'indexing' => [
        'batch_size' => env('QDRANT_BATCH_SIZE', 100),
        'chunk_size' => env('QDRANT_CHUNK_SIZE', 1000),
        'chunk_overlap' => env('QDRANT_CHUNK_OVERLAP', 200),
        'embedding_model' => env('QDRANT_EMBEDDING_MODEL', 'text-embedding-ada-002'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Filtering Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for permission-based filtering during search.
    |
    */

    'filtering' => [
        'enabled' => env('QDRANT_FILTERING_ENABLED', true),
        'fields' => [
            'team_id',
            'union_id',
            'document_type',
            'access_level',
            'created_by',
        ],
    ],
];
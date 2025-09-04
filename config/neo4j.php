<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Neo4j Graph Database Configuration
    |--------------------------------------------------------------------------
    |
    | This configuration file contains the settings for the Neo4j graph
    | database used for storing knowledge relationships in the AI chatbot.
    |
    */

    'host' => env('NEO4J_HOST', 'localhost'),

    'port' => env('NEO4J_PORT', 7687),

    'database' => env('NEO4J_DATABASE', 'neo4j'),

    'username' => env('NEO4J_USERNAME', 'neo4j'),

    'password' => env('NEO4J_PASSWORD'),

    'timeout' => env('NEO4J_TIMEOUT', 30),

    /*
    |--------------------------------------------------------------------------
    | Connection Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for Neo4j connection settings.
    |
    */

    'connection' => [
        'scheme' => env('NEO4J_SCHEME', 'bolt'),
        'ssl' => env('NEO4J_SSL', false),
        'max_connections' => env('NEO4J_MAX_CONNECTIONS', 10),
        'connection_timeout' => env('NEO4J_CONNECTION_TIMEOUT', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Knowledge Graph Schema
    |--------------------------------------------------------------------------
    |
    | Configuration for the knowledge graph schema and relationships.
    |
    */

    'schema' => [
        'nodes' => [
            'Document' => [
                'properties' => ['id', 'title', 'path', 'type', 'created_at', 'updated_at'],
                'indexes' => ['id', 'path', 'type'],
            ],
            'User' => [
                'properties' => ['id', 'name', 'email', 'role'],
                'indexes' => ['id', 'email'],
            ],
            'Team' => [
                'properties' => ['id', 'name', 'description'],
                'indexes' => ['id', 'name'],
            ],
            'Union' => [
                'properties' => ['id', 'name', 'description'],
                'indexes' => ['id', 'name'],
            ],
            'Topic' => [
                'properties' => ['id', 'name', 'description'],
                'indexes' => ['id', 'name'],
            ],
            'Keyword' => [
                'properties' => ['id', 'word', 'weight'],
                'indexes' => ['id', 'word'],
            ],
        ],
        'relationships' => [
            'BELONGS_TO' => ['from' => 'Document', 'to' => 'Team'],
            'BELONGS_TO_UNION' => ['from' => 'Document', 'to' => 'Union'],
            'MEMBER_OF' => ['from' => 'User', 'to' => 'Team'],
            'MEMBER_OF_UNION' => ['from' => 'User', 'to' => 'Union'],
            'RELATED_TO' => ['from' => 'Document', 'to' => 'Topic'],
            'CONTAINS' => ['from' => 'Document', 'to' => 'Keyword'],
            'SIMILAR_TO' => ['from' => 'Document', 'to' => 'Document'],
            'REFERENCES' => ['from' => 'Document', 'to' => 'Document'],
            'CREATED_BY' => ['from' => 'Document', 'to' => 'User'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Query Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for graph query operations.
    |
    */

    'query' => [
        'max_results' => env('NEO4J_MAX_RESULTS', 50),
        'timeout' => env('NEO4J_QUERY_TIMEOUT', 10),
        'memory_limit' => env('NEO4J_MEMORY_LIMIT', '1G'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Indexing Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for graph indexing and relationship building.
    |
    */

    'indexing' => [
        'batch_size' => env('NEO4J_BATCH_SIZE', 1000),
        'similarity_threshold' => env('NEO4J_SIMILARITY_THRESHOLD', 0.8),
        'max_relationships_per_node' => env('NEO4J_MAX_RELATIONSHIPS', 100),
    ],
];
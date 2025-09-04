<?php

namespace Condoedge\Chatbot\Console\Commands;

use Illuminate\Console\Command;
use Condoedge\Chatbot\Services\AI\Neo4jService;
use App\Models\User;
use App\Models\Team;
use App\Models\Condo\Union;
use Condoedge\Chatbot\Models\ChatbotDocumentEmbedding;
use Illuminate\Support\Facades\Log;

class ChatbotSyncGraph extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'chatbot:sync-graph 
                            {--force : Force complete resync of all data}
                            {--dry-run : Show what would be synced without making changes}
                            {--users : Sync only users}
                            {--teams : Sync only teams}
                            {--unions : Sync only unions}
                            {--documents : Sync only documents}
                            {--relationships : Sync only relationships}
                            {--batch-size=100 : Number of records to process per batch}';

    /**
     * The console command description.
     */
    protected $description = 'Sync application data to Neo4j graph database for AI-powered chatbot relationships';

    protected Neo4jService $neo4jService;

    public function __construct(Neo4jService $neo4jService)
    {
        parent::__construct();
        $this->neo4jService = $neo4jService;
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('🚀 Starting Neo4j Graph Sync...');
        
        $isDryRun = $this->option('dry-run');
        $batchSize = (int) $this->option('batch-size');
        
        if ($isDryRun) {
            $this->warn('🔍 DRY RUN MODE - No changes will be made');
        }

        // Check Neo4j availability
        if (!$this->neo4jService->isAvailable()) {
            $this->error('❌ Neo4j service is not available. Please check your connection.');
            return self::FAILURE;
        }

        // Initialize database schema
        if (!$isDryRun) {
            $this->info('🏗️  Initializing Neo4j database schema...');
            if (!$this->neo4jService->initializeDatabase()) {
                $this->error('❌ Failed to initialize Neo4j database');
                return self::FAILURE;
            }
            $this->info('✅ Database schema initialized');
        }

        // Determine what to sync
        $syncUsers = $this->option('users') || !$this->hasSpecificSyncOptions();
        $syncTeams = $this->option('teams') || !$this->hasSpecificSyncOptions();
        $syncUnions = $this->option('unions') || !$this->hasSpecificSyncOptions();
        $syncDocuments = $this->option('documents') || !$this->hasSpecificSyncOptions();
        $syncRelationships = $this->option('relationships') || !$this->hasSpecificSyncOptions();

        $startTime = microtime(true);
        $totalSynced = 0;

        try {
            // Sync Users
            if ($syncUsers) {
                $totalSynced += $this->syncUsers($batchSize, $isDryRun);
            }

            // Sync Teams
            if ($syncTeams) {
                $totalSynced += $this->syncTeams($batchSize, $isDryRun);
            }

            // Sync Unions
            if ($syncUnions) {
                $totalSynced += $this->syncUnions($batchSize, $isDryRun);
            }

            // Sync Documents
            if ($syncDocuments) {
                $totalSynced += $this->syncDocuments($batchSize, $isDryRun);
            }

            // Sync Relationships
            if ($syncRelationships) {
                $totalSynced += $this->syncRelationships($batchSize, $isDryRun);
            }

            $duration = round(microtime(true) - $startTime, 2);
            
            $this->info("✅ Graph sync completed successfully!");
            $this->info("📊 Total records processed: {$totalSynced}");
            $this->info("⏱️  Duration: {$duration} seconds");

            // Show database statistics
            if (!$isDryRun) {
                $this->showDatabaseStats();
            }

            return self::SUCCESS;

        } catch (\Exception $e) {
            $this->error("❌ Graph sync failed: " . $e->getMessage());
            Log::error('Neo4j graph sync failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return self::FAILURE;
        }
    }

    /**
     * Sync users to Neo4j
     */
    protected function syncUsers(int $batchSize, bool $isDryRun): int
    {
        $this->info('👥 Syncing users...');
        
        $totalUsers = User::count();
        $this->info("Found {$totalUsers} users to sync");
        
        if ($isDryRun) {
            return $totalUsers;
        }

        $synced = 0;
        $bar = $this->output->createProgressBar($totalUsers);
        $bar->start();

        User::chunk($batchSize, function ($users) use (&$synced, $bar) {
            foreach ($users as $user) {
                $success = $this->neo4jService->createUserNode([
                    'id' => $user->id,
                    'name' => $user->name ?? '',
                    'email' => $user->email ?? '',
                    'role' => $user->role ?? 'user',
                    'created_at' => $user->created_at ? $user->created_at->toISOString() : now()->toISOString(),
                    'updated_at' => $user->updated_at ? $user->updated_at->toISOString() : now()->toISOString(),
                ]);

                if ($success) {
                    $synced++;
                }
                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine();
        $this->info("✅ Synced {$synced}/{$totalUsers} users");
        
        return $synced;
    }

    /**
     * Sync teams to Neo4j
     */
    protected function syncTeams(int $batchSize, bool $isDryRun): int
    {
        $this->info('🏢 Syncing teams...');
        
        $totalTeams = Team::count();
        $this->info("Found {$totalTeams} teams to sync");
        
        if ($isDryRun) {
            return $totalTeams;
        }

        $synced = 0;
        $bar = $this->output->createProgressBar($totalTeams);
        $bar->start();

        Team::chunk($batchSize, function ($teams) use (&$synced, $bar) {
            foreach ($teams as $team) {
                $success = $this->neo4jService->createTeamNode([
                    'id' => $team->id,
                    'name' => $team->name ?? '',
                    'description' => $team->description ?? '',
                    'created_at' => $team->created_at ? $team->created_at->toISOString() : now()->toISOString(),
                    'updated_at' => $team->updated_at ? $team->updated_at->toISOString() : now()->toISOString(),
                ]);

                if ($success) {
                    $synced++;
                }
                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine();
        $this->info("✅ Synced {$synced}/{$totalTeams} teams");
        
        return $synced;
    }

    /**
     * Sync unions to Neo4j
     */
    protected function syncUnions(int $batchSize, bool $isDryRun): int
    {
        $this->info('🏘️  Syncing unions...');
        
        $totalUnions = Union::count();
        $this->info("Found {$totalUnions} unions to sync");
        
        if ($isDryRun) {
            return $totalUnions;
        }

        $synced = 0;
        $bar = $this->output->createProgressBar($totalUnions);
        $bar->start();

        Union::chunk($batchSize, function ($unions) use (&$synced, $bar) {
            foreach ($unions as $union) {
                $success = $this->neo4jService->createUnionNode([
                    'id' => $union->id,
                    'name' => $union->name ?? '',
                    'description' => $union->description ?? '',
                    'created_at' => $union->created_at ? $union->created_at->toISOString() : now()->toISOString(),
                    'updated_at' => $union->updated_at ? $union->updated_at->toISOString() : now()->toISOString(),
                ]);

                if ($success) {
                    $synced++;
                }
                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine();
        $this->info("✅ Synced {$synced}/{$totalUnions} unions");
        
        return $synced;
    }

    /**
     * Sync documents to Neo4j
     */
    protected function syncDocuments(int $batchSize, bool $isDryRun): int
    {
        $this->info('📄 Syncing documents...');
        
        $totalDocs = ChatbotDocumentEmbedding::count();
        $this->info("Found {$totalDocs} documents to sync");
        
        if ($isDryRun) {
            return $totalDocs;
        }

        $synced = 0;
        $bar = $this->output->createProgressBar($totalDocs);
        $bar->start();

        ChatbotDocumentEmbedding::chunk($batchSize, function ($documents) use (&$synced, $bar) {
            foreach ($documents as $doc) {
                $success = $this->neo4jService->createDocumentNode([
                    'id' => $doc->qdrant_point_id,
                    'title' => $this->extractTitleFromPath($doc->document_path),
                    'path' => $doc->document_path,
                    'type' => $doc->document_type,
                    'created_at' => $doc->created_at ? $doc->created_at->toISOString() : now()->toISOString(),
                    'updated_at' => $doc->updated_at ? $doc->updated_at->toISOString() : now()->toISOString(),
                ]);

                if ($success) {
                    $synced++;
                }
                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine();
        $this->info("✅ Synced {$synced}/{$totalDocs} documents");
        
        return $synced;
    }

    /**
     * Sync relationships between entities
     */
    protected function syncRelationships(int $batchSize, bool $isDryRun): int
    {
        $this->info('🔗 Syncing relationships...');
        
        if ($isDryRun) {
            $userTeamRelationships = \DB::table('team_user')->count();
            $documentTeamRelationships = ChatbotDocumentEmbedding::whereNotNull('team_id')->count();
            $documentUnionRelationships = ChatbotDocumentEmbedding::whereNotNull('union_id')->count();
            
            $total = $userTeamRelationships + $documentTeamRelationships + $documentUnionRelationships;
            $this->info("Would sync {$total} relationships");
            return $total;
        }

        $synced = 0;

        // Sync user-team relationships
        $synced += $this->syncUserTeamRelationships($batchSize);

        // Sync document-team relationships
        $synced += $this->syncDocumentTeamRelationships($batchSize);

        // Sync document-union relationships
        $synced += $this->syncDocumentUnionRelationships($batchSize);

        $this->info("✅ Synced {$synced} relationships");
        
        return $synced;
    }

    /**
     * Sync user-team relationships
     */
    protected function syncUserTeamRelationships(int $batchSize): int
    {
        $this->info('  👥 Syncing user-team relationships...');
        
        $synced = 0;
        
        \DB::table('team_user')->orderBy('id')->chunk($batchSize, function ($relationships) use (&$synced) {
            foreach ($relationships as $rel) {
                $success = $this->neo4jService->createUserTeamRelationship(
                    $rel->user_id,
                    $rel->team_id,
                    $rel->role ?? 'member'
                );
                
                if ($success) {
                    $synced++;
                }
            }
        });

        return $synced;
    }

    /**
     * Sync document-team relationships
     */
    protected function syncDocumentTeamRelationships(int $batchSize): int
    {
        $this->info('  📄 Syncing document-team relationships...');
        
        $synced = 0;
        
        ChatbotDocumentEmbedding::whereNotNull('team_id')
            ->chunk($batchSize, function ($documents) use (&$synced) {
                foreach ($documents as $doc) {
                    $success = $this->neo4jService->createDocumentTeamRelationship(
                        $doc->qdrant_point_id,
                        $doc->team_id
                    );
                    
                    if ($success) {
                        $synced++;
                    }
                }
            });

        return $synced;
    }

    /**
     * Sync document-union relationships
     */
    protected function syncDocumentUnionRelationships(int $batchSize): int
    {
        $this->info('  🏘️  Syncing document-union relationships...');
        
        $synced = 0;
        
        ChatbotDocumentEmbedding::whereNotNull('union_id')
            ->chunk($batchSize, function ($documents) use (&$synced) {
                foreach ($documents as $doc) {
                    $success = $this->neo4jService->createDocumentUnionRelationship(
                        $doc->qdrant_point_id,
                        $doc->union_id
                    );
                    
                    if ($success) {
                        $synced++;
                    }
                }
            });

        return $synced;
    }

    /**
     * Show database statistics
     */
    protected function showDatabaseStats(): void
    {
        $this->info('📊 Neo4j Database Statistics:');
        
        $stats = $this->neo4jService->getDatabaseStats();
        
        if (empty($stats)) {
            $this->warn('Could not retrieve database statistics');
            return;
        }

        $this->table(
            ['Entity Type', 'Count'],
            [
                ['Documents', number_format($stats['documents'] ?? 0)],
                ['Users', number_format($stats['users'] ?? 0)],
                ['Teams', number_format($stats['teams'] ?? 0)],
                ['Unions', number_format($stats['unions'] ?? 0)],
                ['Keywords', number_format($stats['keywords'] ?? 0)],
                ['Relationships', number_format($stats['relationships'] ?? 0)],
            ]
        );
    }

    /**
     * Check if any specific sync options are provided
     */
    protected function hasSpecificSyncOptions(): bool
    {
        return $this->option('users') || 
               $this->option('teams') || 
               $this->option('unions') || 
               $this->option('documents') || 
               $this->option('relationships');
    }

    /**
     * Extract title from document path
     */
    protected function extractTitleFromPath(string $path): string
    {
        $filename = basename($path);
        $title = pathinfo($filename, PATHINFO_FILENAME);
        
        // Clean up the title
        $title = str_replace(['_', '-'], ' ', $title);
        $title = ucwords($title);
        
        return $title;
    }
}
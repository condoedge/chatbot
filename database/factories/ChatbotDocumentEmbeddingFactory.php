<?php

namespace Condoedge\Chatbot\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\ChatbotDocumentEmbedding>
 */
class ChatbotDocumentEmbeddingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'document_path' => 'documents/' . $this->faker->word . '.txt',
            'chunk_id' => $this->faker->uuid,
            'content' => $this->faker->paragraphs(3, true),
            'content_hash' => $this->faker->md5,
            'team_id' => null,
            'union_id' => null,
            'document_type' => $this->faker->randomElement(['general_document', 'team_document', 'union_document', 'financial_document']),
            'access_level' => $this->faker->randomElement(['general', 'team', 'union', 'financial']),
            'metadata' => [
                'chunk_index' => $this->faker->numberBetween(0, 10),
                'total_chunks' => $this->faker->numberBetween(1, 20),
                'file_size' => $this->faker->numberBetween(1000, 100000),
                'file_extension' => 'txt',
                'modified_at' => $this->faker->dateTime->format('Y-m-d H:i:s'),
            ],
            'qdrant_point_id' => $this->faker->uuid,
            'embedded_at' => $this->faker->dateTimeBetween('-1 month', 'now'),
        ];
    }
}

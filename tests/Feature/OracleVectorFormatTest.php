<?php

namespace XLaravel\Embedding\Driver\Oracle\Tests\Feature;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\Attributes\WithEnv;
use XLaravel\Embedding\Contracts\VectorStore;
use XLaravel\Embedding\Driver\Oracle\OracleVectorFormat;
use XLaravel\Embedding\Driver\Oracle\Tests\Fixtures\Models\Post;
use XLaravel\Embedding\Driver\Oracle\Tests\Fixtures\Models\VenueWithPayload;
use XLaravel\Embedding\Driver\Oracle\Tests\TestCase;

class OracleVectorFormatTest extends TestCase
{
    protected function usesInt8($app): void
    {
        $app['config']->set('embedding-oracle-driver.format', 'INT8');
    }

    public function test_float32_serializes_the_values_unchanged(): void
    {
        $this->assertSame('[0.5,-0.25,0]', OracleVectorFormat::Float32->serialize([0.5, -0.25, 0.0]));
    }

    public function test_int8_scales_the_values_to_the_full_range(): void
    {
        $this->assertSame('[64,-127,0]', OracleVectorFormat::Int8->serialize([0.01, -0.02, 0.0]));
    }

    public function test_int8_serializes_a_zero_vector(): void
    {
        $this->assertSame('[0,0]', OracleVectorFormat::Int8->serialize([0.0, 0.0]));
    }

    public function test_the_format_is_case_insensitive(): void
    {
        config(['embedding-oracle-driver.format' => 'int8']);

        $this->assertSame(OracleVectorFormat::Int8, OracleVectorFormat::fromConfig());
    }

    public function test_an_unsupported_format_throws(): void
    {
        config(['embedding-oracle-driver.format' => 'BINARY']);

        $this->expectException(InvalidArgumentException::class);

        OracleVectorFormat::fromConfig();
    }

    public function test_the_default_column_is_float32(): void
    {
        $this->assertStringContainsString('FLOAT32', $this->columnDefinition());
    }

    #[DefineEnvironment('usesInt8')]
    public function test_the_migration_creates_an_int8_column(): void
    {
        $this->assertStringContainsString('INT8', $this->columnDefinition());
    }

    #[DefineEnvironment('usesInt8')]
    public function test_int8_vectors_are_stored_and_searched(): void
    {
        [$first, $second] = [$this->randomVector(1), $this->randomVector(2)];

        $post1 = $this->createPost('Laravel', $first);
        $post2 = $this->createPost('Django', $second);

        $results = Post::similarTo($first, limit: 2);

        $this->assertSame([$post1->id, $post2->id], $results->pluck('id')->all());
        $this->assertEqualsWithDelta(1.0, $results[0]->similarity_score, 0.001);
        $this->assertEqualsWithDelta($this->cosine($first, $second), $results[1]->similarity_score, 0.005);

        $stored = DB::selectOne(
            'SELECT DBMS_LOB.SUBSTR(FROM_VECTOR(vector RETURNING CLOB), 4000, 1) AS vector FROM embeddings WHERE embeddable_id = ?',
            [$post1->id]
        )->vector;

        $this->assertStringStartsWith($stored, OracleVectorFormat::Int8->serialize($first));
    }

    #[DefineEnvironment('usesInt8')]
    public function test_int8_vectors_can_be_overwritten(): void
    {
        $post = $this->createPost('Laravel', $this->randomVector(1));
        $replacement = $this->randomVector(2);

        app(VectorStore::class)->store($post, $replacement, 'default');

        $this->assertEqualsWithDelta(1.0, Post::similarTo($replacement, limit: 1)->first()->similarity_score, 0.001);
    }

    #[WithEnv('EMBEDDING_ORACLE_FORMAT', 'INT8')]
    public function test_the_format_is_read_from_the_environment(): void
    {
        $this->assertSame(OracleVectorFormat::Int8, OracleVectorFormat::fromConfig());
        $this->assertStringContainsString('INT8', $this->columnDefinition());
    }

    #[DefineEnvironment('usesInt8')]
    public function test_int8_search_respects_the_threshold_and_where(): void
    {
        $vector = $this->randomVector(1);

        $post1 = $this->createPost('Laravel', $vector);
        $post2 = $this->createPost('Symfony', $vector);
        $this->createPost('Django', $this->randomVector(2));

        $this->assertEqualsCanonicalizing(
            [$post1->id, $post2->id],
            Post::similarTo($vector, limit: 10, threshold: 0.9)->pluck('id')->all(),
        );
        $this->assertSame(
            [$post2->id],
            Post::similarTo($vector, limit: 10, threshold: 0.9, where: fn ($q) => $q->where('title', 'Symfony'))->pluck('id')->all(),
        );
    }

    #[DefineEnvironment('usesInt8')]
    public function test_int8_search_respects_the_payload_filter(): void
    {
        VenueWithPayload::create(['name' => 'Alpha', 'province_id' => 34, 'category_id' => 3, 'active' => true]);
        $beta = VenueWithPayload::create(['name' => 'Beta', 'province_id' => 6, 'category_id' => 3, 'active' => true]);

        $this->assertSame(
            [$beta->id],
            VenueWithPayload::similarTo($this->randomVector(1), limit: 10, threshold: 0.0, filter: ['province_id' => 6])->pluck('id')->all(),
        );
    }

    #[DefineEnvironment('usesInt8')]
    public function test_int8_works_with_most_similar_and_similar_to_text(): void
    {
        $vector = $this->randomVector(1);

        $source = $this->createPost('Laravel', $vector);
        $twin = $this->createPost('Symfony', $vector);
        $other = $this->createPost('Django', $this->randomVector(2));

        $results = $source->mostSimilar(limit: 2);

        $this->assertSame([$twin->id, $other->id], $results->pluck('id')->all());
        $this->assertEqualsWithDelta(1.0, $results[0]->similarity_score, 0.001);
        $this->assertCount(3, Post::similarToText('framework', limit: 10, threshold: 0.0));
    }

    private function createPost(string $title, array $vector): Post
    {
        $post = Post::withoutEmbedding(fn () => Post::create(['title' => $title, 'body' => 'Content']));

        app(VectorStore::class)->store($post, $vector, 'default');

        return $post;
    }

    /**
     * @return array<int, float>
     */
    private function randomVector(int $seed): array
    {
        mt_srand($seed);

        return array_map(fn () => mt_rand(-1000, 1000) / 50000, range(1, config('embedding.dimensions')));
    }

    private function cosine(array $a, array $b): float
    {
        $dot = fn (array $x, array $y) => array_sum(array_map(fn ($i, $j) => $i * $j, $x, $y));

        return $dot($a, $b) / sqrt($dot($a, $a) * $dot($b, $b));
    }

    private function columnDefinition(): string
    {
        return DB::selectOne("SELECT vector_info FROM user_tab_columns WHERE table_name = 'EMBEDDINGS' AND column_name = 'VECTOR'")->vector_info;
    }
}

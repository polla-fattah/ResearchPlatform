<?php

namespace Tests\Feature;

use App\Services\GeospatialService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HadithsV4EnrichmentsTest extends TestCase
{
    public function test_corpus_topics_and_ltree_subtree_endpoints(): void
    {
        $res = $this->getJson('/api/v1/corpus/topics?limit=10');
        $res->assertStatus(200)
            ->assertJsonPath('success', true);
        $items = $res->json('data.items');
        $this->assertNotEmpty($items);

        $firstId = $items[0]['id'];
        $sub = $this->getJson("/api/v1/corpus/topics/{$firstId}/subtree?limit=20");
        $sub->assertStatus(200)
            ->assertJsonPath('success', true);
        $this->assertGreaterThan(0, $sub->json('data.total_returned'));
    }

    public function test_similar_families_uses_hadithresearch_embeddings(): void
    {
        $res = $this->getJson('/api/v1/corpus/families/1/similar?limit=5');
        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.family_id', 1)
            ->assertJsonPath('data.model', 'gemini-embedding-001');

        $neighbors = $res->json('data.similar_families');
        $this->assertCount(5, $neighbors);
        $this->assertGreaterThan(0.5, (float) $neighbors[0]['cosine_similarity']);
    }

    public function test_geospatial_service_enriches_narrator_from_corpus_narrator_geo_ext(): void
    {
        // Pick a narrator who has iqama in corpus.narrator_geo_ext (e.g. Medina/Kufa/Baghdad)
        $nid = DB::connection('pgsql_corpus')
            ->table('narrator_geo_ext')
            ->where('iqama', 'LIKE', '%المدينة%')
            ->value('narrator_id');
        $this->assertNotNull($nid);

        $svc = new GeospatialService();
        $traj = $svc->getNarratorTrajectory((int) $nid);
        $this->assertGreaterThan(0, $traj['total_trajectory_points']);
        $this->assertSame('Madinah', $traj['stops'][0]['place_name_en']);
    }

    public function test_corpus_connection_is_enforced_read_only(): void
    {
        $denied = false;
        try {
            DB::connection('pgsql_corpus')->statement(
                "UPDATE corpus.hadiths SET record_status = 'active' WHERE id = (SELECT id FROM corpus.hadiths LIMIT 1)"
            );
        } catch (\Throwable $e) {
            $denied = str_contains(strtolower($e->getMessage()), 'permission denied');
        }
        $this->assertTrue($denied, 'Expected pgsql_corpus role (hadithresearch_app) to be denied UPDATE on corpus.hadiths');
    }
}

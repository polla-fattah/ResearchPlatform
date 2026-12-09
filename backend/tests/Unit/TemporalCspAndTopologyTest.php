<?php

namespace Tests\Unit;

use App\Services\IsnadTopologyService;
use App\Services\TemporalCspService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TemporalCspAndTopologyTest extends TestCase
{
    public function test_missing_student_birth_never_fabricates_impossible_meeting(): void
    {
        $svc = new TemporalCspService();
        // Teacher died 150 AH, student died 235 AH (lived ~85 years; birth year unknown)
        $res = $svc->checkTeacherStudentPair('Teacher A', null, 150, 'Student B', null, 235);

        $this->assertSame('inconclusive', $res['status']);
        $this->assertSame('INCONCLUSIVE_MISSING_STUDENT_BIRTH', $res['verdict']);
        $this->assertNull($res['proof_certificate']['is_anachronistic']);
    }

    public function test_known_student_birth_enforces_impossibility_and_tamyiz(): void
    {
        $svc = new TemporalCspService();

        $imp = $svc->checkTeacherStudentPair('Teacher A', 80, 150, 'Student B', 160, 230);
        $this->assertSame('pseudo_attribution', $imp['status']);
        $this->assertSame('IMPOSSIBLE_MEETING', $imp['verdict']);

        $tam = $svc->checkTeacherStudentPair('Teacher A', 80, 150, 'Student B', 146, 220);
        $this->assertSame('anachronistic_inqita', $tam['status']);
        $this->assertSame('INQITA_CONFIRMED', $tam['verdict']);

        $ok = $svc->checkTeacherStudentPair('Teacher A', 80, 150, 'Student B', 130, 210);
        $this->assertSame('feasible_overlap', $ok['status']);
        $this->assertSame('ITTISAL_CHRONOLOGICALLY_FEASIBLE', $ok['verdict']);
    }

    public function test_isnad_topology_loads_real_corpus_sanad_with_death_years(): void
    {
        $sanadId = DB::connection('pgsql_corpus')->table('sanads')->value('id');
        $this->assertNotNull($sanadId);

        $svc = new IsnadTopologyService();
        $result = $svc->analyzeChains([$sanadId]);

        $this->assertSame(1, $result['total_sanads_analyzed']);
        $this->assertGreaterThan(0, $result['total_unique_narrators']);
        $hasDeathYear = collect($result['graph_topology']['nodes'])->contains(fn($n) => $n['death_year'] !== null);
        $this->assertTrue($hasDeathYear, 'Expected at least one narrator in real corpus sanad to have parsed death_year from narrator_geo_ext');
    }
}

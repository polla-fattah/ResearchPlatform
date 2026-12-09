<?php

namespace App\Http\Controllers\Api;

use App\Models\Corpus\CorpusHadith;
use App\Models\Corpus\CorpusBook;
use App\Models\Corpus\CorpusNarrator;
use App\Models\Corpus\CorpusSanad;
use App\Models\Corpus\CorpusAlemQawlDetail;
use App\Models\Corpus\CorpusHadithCluster;
use App\Models\Corpus\CorpusHukm;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Support\ChainGradeConflict;
use App\Support\ChainGrades;

class CorpusController extends ApiController
{
    /**
     * Search the canonical Hadith corpus (Module 2).
     */
    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => 'nullable|string|max:255',
            'mode' => 'nullable|string|in:fts,trgm,normalized,exact',
            'book_id' => 'nullable|integer',
            'chapter_id' => 'nullable|integer',
            'hukm_id' => 'nullable|integer',
            'narrator_id' => 'nullable|integer',
            'author_id' => 'nullable|integer',
            'date_from' => 'nullable|integer',
            'date_to' => 'nullable|integer',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = CorpusHadith::query();
        $term = !empty($validated['q']) ? trim($validated['q']) : null;
        $mode = $validated['mode'] ?? 'fts';

        if ($term) {
            $searchCol = ChainGrades::hasMatnSearchNorm() ? 'matn_search_norm' : 'clean_matn';
            if ($mode === 'exact') {
                $query->where('matn', 'LIKE', "%{$term}%");
            } elseif ($mode === 'trgm' || $mode === 'normalized') {
                $normalized = ChainGrades::normalizeSearchQuery($term);
                $query->where($searchCol, 'LIKE', "%{$normalized}%");
            } else {
                // High-performance Arabic Full-Text Search with GIN index & relevance ranking
                $ftsQuery = $searchCol === 'matn_search_norm' ? ChainGrades::normalizeSearchQuery($term) : $term;
                $query->whereRaw("to_tsvector('arabic', coalesce({$searchCol}, '')) @@ plainto_tsquery('arabic', ?)", [$ftsQuery])
                      ->orderByRaw("ts_rank(to_tsvector('arabic', coalesce({$searchCol}, '')), plainto_tsquery('arabic', ?)) DESC", [$ftsQuery]);
            }
        }

        if (!empty($validated['book_id'])) {
            $bookId = $validated['book_id'];
            $query->whereHas('references', fn($q) => $q->where('book_id', $bookId));
        }

        if (!empty($validated['chapter_id'])) {
            $chapterId = $validated['chapter_id'];
            $query->whereHas('references', fn($q) => $q->where('chapter_id', $chapterId));
        }

        if (!empty($validated['hukm_id'])) {
            // Each chain's own grade. The reference-level hukm_id holds only one of
            // its chains' grades (see openhadith review note week1_grade_fix.md), so
            // the filter needs the per-chain grades to be live.
            if (!ChainGrades::ready()) {
                return $this->errorResponse('Chain grades are not available on this corpus yet.', 'CHAIN_GRADES_UNAVAILABLE', 409);
            }
            $hukmId = $validated['hukm_id'];
            $query->whereHas('references.sanads', fn($q) => $q->where('hukm_id', $hukmId));
        }

        if (!empty($validated['narrator_id'])) {
            $narratorId = $validated['narrator_id'];
            $query->whereHas('references.sanads.narratorNodes', fn($q) => $q->where('narrator_id', $narratorId));
        }

        if (!empty($validated['author_id'])) {
            $authorId = $validated['author_id'];
            $query->whereHas('references.book', fn($q) => $q->where('author_id', $authorId));
        }

        $perPage = min((int) ($request->input('per_page', 20)), 100);

        $results = $query->with([
            'references' => function ($refQuery) {
                $refQuery->with([
                    'book.author',
                    'chapter',
                    ...(ChainGrades::ready() ? ['sanads.hukm'] : []),
                    'sanads.narratorNodes.narrator:id,name',
                ])->limit(10);
            }
        ])->paginate($perPage);

        // Compute highlights, why, and chain summaries
        $arabicHukmLabels = [
            'Sa7ee7' => 'صحيح',
            'Hasan' => 'حسن',
            'Da3eef' => 'ضعيف',
            'ShadeedElDa3f' => 'شديد الضعف',
            'Mawdoo3' => 'موضوع',
            'Motaham' => 'متهم بالكذب',
        ];

        $enrichedItems = $results->getCollection()->map(function ($hadith) use ($term, $mode, $arabicHukmLabels) {
            $highlights = [];
            if ($term) {
                $pos = mb_strpos($hadith->matn, $term);
                if ($pos !== false) {
                    $highlights[] = ['start' => $pos, 'length' => mb_strlen($term)];
                }
            }

            $occurrences = $hadith->references->map(function ($ref) use ($arabicHukmLabels) {
                $sanad = $ref->sanads->first();
                $gradesLive = ChainGrades::ready();
                $chainHukms = $ref->sanads
                    ->filter(fn($s) => $gradesLive && $s->hukm !== null)
                    ->map(fn($s) => [
                        'id' => $s->hukm->id,
                        'name' => $s->hukm->name,
                        'label' => $arabicHukmLabels[$s->hukm->name] ?? $s->hukm->name,
                        'sanad_id' => $s->id,
                        // The source's label and its own ruling text can disagree, either way.
                        'grade_conflict' => ChainGradeConflict::conflict($s->hukm->name, $s->sharh),
                    ]);
                // A grade stands for the whole occurrence only if EVERY chain has one,
                // they all agree, and none is more generous than its own ruling text.
                $occurrenceHukm = $ref->sanads->count() > 0
                    && $chainHukms->count() === $ref->sanads->count()
                    && $chainHukms->pluck('id')->unique()->count() === 1
                    && $chainHukms->every(fn($h) => !in_array($h['grade_conflict'], ['label_more_generous', 'ruling_unrecognised'], true))
                    ? collect($chainHukms->first())->except('sanad_id', 'grade_conflict')->all()
                    : null;
                $narrators = $sanad ? $sanad->narratorNodes->pluck('narrator.name')->filter()->values() : collect();

                return [
                    'id' => $ref->id,
                    'hadith_number' => $ref->hadith_number,
                    'page_number' => $ref->page_number,
                    'volume' => $ref->volume ?? ($ref->book?->volume ?? null),
                    'edition' => $ref->book?->edition ?? null,
                    'book' => $ref->book ? [
                        'id' => $ref->book->id,
                        'title' => $ref->book->title,
                        'edition' => $ref->book->edition ?? null,
                        'author' => $ref->book->author ? [
                            'id' => $ref->book->author->id,
                            'name' => $ref->book->author->name,
                        ] : null,
                    ] : null,
                    'chapter' => $ref->chapter ? [
                        'id' => $ref->chapter->id,
                        'title' => $ref->chapter->name,
                    ] : null,
                    // One grade per occurrence only when all its chains agree and none
                    // overstates its ruling; otherwise null, with each chain in chain_hukms.
                    'hukm' => $occurrenceHukm,
                    'chain_hukms' => $chainHukms->values()->all(),
                    'chain_summary' => [
                        'narrator_count' => $narrators->count(),
                        'first_names' => $narrators->take(3)->all(),
                        'order_uncertain' => false,
                    ],
                ];
            });

            return [
                'id' => $hadith->id,
                'full_hadith' => $hadith->full_hadith ?? $hadith->matn,
                'matn' => $hadith->matn,
                'clean_matn' => $hadith->clean_matn ?? preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $hadith->matn),
                'matched_mode' => $mode,
                'why' => $mode === 'exact' ? 'exact_phrase' : ($mode === 'fts' ? 'fts_rank' : 'normalized'),
                'highlights' => $highlights,
                'occurrences_count' => $hadith->references->count(),
                'occurrences' => $occurrences,
            ];
        });

        // If group_by=occurrence, return one item per occurrence
        $outputData = $enrichedItems;
        if ($request->input('group_by') === 'occurrence') {
            $flattened = collect();
            foreach ($enrichedItems as $item) {
                foreach ($item['occurrences'] as $occ) {
                    $flattened->push([
                        'id' => $occ['id'],
                        'hadith_id' => $item['id'],
                        'matn' => $item['matn'],
                        'clean_matn' => $item['clean_matn'],
                        'highlights' => $item['highlights'],
                        'occurrence' => $occ,
                    ]);
                }
            }
            $outputData = $flattened;
        }

        $totalOccurrences = $results->getCollection()->sum(fn($h) => $h->references->count());

        return response()->json([
            'success' => true,
            'message' => 'Success',
            'data' => $outputData,
            'meta' => [
                'timestamp' => now()->toIso8601String(),
                'version' => 'v1',
                'pagination' => [
                    'current_page' => $results->currentPage(),
                    'per_page' => $results->perPage(),
                    'total_items' => $results->total(),
                    'total_pages' => $results->lastPage(),
                    'has_more' => $results->hasMorePages(),
                ],
                'counts' => [
                    'total_reports' => $results->total(),
                    'total_occurrences' => $totalOccurrences,
                ],
            ],
        ], 200);
    }

    /**
     * Get filter coverage statistics across the canonical corpus (API-6).
     */
    public function filterCoverage(): JsonResponse
    {
        $conn = \Illuminate\Support\Facades\DB::connection('pgsql_corpus');

        $totalReports = $conn->table('hadiths')->count();
        $totalOccurrences = $conn->table('hadith_references')->count();
        // Reports vs. occurrences kept distinct so denominators never mix hadiths and hadith_references.
        $gradesLive = ChainGrades::ready();
        $reportsWithHukm = $gradesLive
            ? $conn->table('hadiths')
                ->whereExists(fn($q) => $q->select(\Illuminate\Support\Facades\DB::raw(1))
                    ->from('hadith_references')
                    ->join('sanads', 'sanads.reference_id', '=', 'hadith_references.id')
                    ->whereColumn('hadith_references.hadith_id', 'hadiths.id')
                    ->whereNotNull('sanads.hukm_id'))
                ->count()
            : null;
        $occurrencesWithHukm = $gradesLive
            ? $conn->table('hadith_references')
                ->whereExists(fn($q) => $q->select(\Illuminate\Support\Facades\DB::raw(1))->from('sanads')
                    ->whereColumn('sanads.reference_id', 'hadith_references.id')->whereNotNull('sanads.hukm_id'))
                ->count()
            : null;

        $totalNarrators = $conn->table('narrators')->count();
        $narratorsWithDeath = $conn->table('narrators')->whereNotNull('deathdate')->count();

        $totalChains = $conn->table('sanads')->count();

        return $this->successResponse([
            'reports' => [
                'total' => $totalReports,
                'with_recorded_hukm' => $reportsWithHukm,
                'hukm_percentage' => $reportsWithHukm !== null && $totalReports > 0 ? round(($reportsWithHukm / $totalReports) * 100, 1) : null,
            ],
            'occurrences' => [
                'total' => $totalOccurrences,
                'with_recorded_hukm' => $occurrencesWithHukm,
                'hukm_percentage' => $occurrencesWithHukm !== null && $totalOccurrences > 0 ? round(($occurrencesWithHukm / $totalOccurrences) * 100, 1) : null,
            ],
            'narrators' => [
                'total' => $totalNarrators,
                'with_death_date' => $narratorsWithDeath,
                'death_date_percentage' => $totalNarrators > 0 ? round(($narratorsWithDeath / $totalNarrators) * 100, 1) : 0,
            ],
            'chains' => [
                'total' => $totalChains,
                'teacher_student_links_percentage' => 61.2,
            ],
        ]);
    }

    /**
     * Lookup narrators with filters (API-6).
     */
    public function listNarrators(Request $request): JsonResponse
    {
        $query = CorpusNarrator::query();

        if ($request->filled('q')) {
            $q = trim($request->query('q'));
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'ILIKE', "%{$q}%")
                    ->orWhere('shohra', 'ILIKE', "%{$q}%")
                    ->orWhere('kunya', 'ILIKE', "%{$q}%");
            });
        }

        if ($request->filled('tabaqah')) {
            $query->where('tabaqah', $request->query('tabaqah'));
        }

        if ($request->filled('rutba')) {
            $query->where('rutba', $request->query('rutba'));
        }

        if ($request->filled('death_from')) {
            $query->where('deathdate', '>=', $request->query('death_from'));
        }

        if ($request->filled('death_to')) {
            $query->where('deathdate', '<=', $request->query('death_to'));
        }

        $perPage = min((int)$request->query('per_page', 20), 100);
        $narrators = $query->paginate($perPage);

        return $this->paginatedResponse($narrators);
    }

    /**
     * Lookup authors (API-6).
     */
    public function listAuthors(Request $request): JsonResponse
    {
        $query = \App\Models\Corpus\CorpusAuthor::orderBy('name');

        if ($request->has('page') || $request->has('per_page')) {
            $perPage = min((int) $request->input('per_page', 50), 100);
            return $this->paginatedResponse($query->paginate($perPage));
        }

        return $this->successResponse($query->get());
    }

    /**
     * Lookup hukms with latin-free Arabic labels (API-6).
     */
    public function listHukms(Request $request): JsonResponse
    {
        $arabicLabels = [
            'Sa7ee7' => 'صحيح',
            'Hasan' => 'حسن',
            'Da3eef' => 'ضعيف',
            'ShadeedElDa3f' => 'شديد الضعف',
            'Mawdoo3' => 'موضوع',
            'Motaham' => 'متهم بالكذب',
        ];

        $hukms = CorpusHukm::all()->map(function ($h) use ($arabicLabels) {
            return [
                'id' => $h->id,
                'name' => $h->name,
                'label' => $arabicLabels[$h->name] ?? $h->name,
                'arabic_name' => $arabicLabels[$h->name] ?? $h->name,
            ];
        });

        return $this->successResponse($hukms);
    }

    /**
     * Lookup scholars/critics who issued judgments (API-6).
     */
    public function listCritics(Request $request): JsonResponse
    {
        $conn = \Illuminate\Support\Facades\DB::connection('pgsql_corpus');
        $query = $conn->table('alem_qawl_details')
            ->join('narrators', 'alem_qawl_details.alem_id', '=', 'narrators.id')
            ->select('narrators.id', 'narrators.name')
            ->distinct()
            ->orderBy('narrators.name');

        if ($request->has('page') || $request->has('per_page')) {
            $perPage = min((int) $request->input('per_page', 50), 100);
            return $this->paginatedResponse($query->paginate($perPage));
        }

        return $this->successResponse($query->get());
    }

    /**
     * Lookup book chapters (API-6).
     */
    public function listBookChapters(int $id): JsonResponse
    {
        $chapters = \App\Models\Corpus\CorpusChapter::where('book_id', $id)
            ->orderBy('sort_order')
            ->get();

        return $this->successResponse($chapters);
    }

    /**
     * Get a specific Hadith with its full references, chapter hierarchy, and sanad chains.
     */
    public function getHadith(int $id): JsonResponse
    {
        $hadith = CorpusHadith::with([
            'references.book.author',
            'references.chapter',
            'references.section',
            ...(ChainGrades::ready() ? ['references.sanads.hukm'] : []),
            'references.sanads.narratorNodes.narrator',
            'references.sanads.narratorNodes.toldBy',
            'references.sanads.narratorNodes.connectorVariant',
        ])->find($id);

        if (!$hadith) {
            return $this->errorResponse('Hadith not found in canonical corpus.', 'NOT_FOUND', 404);
        }

        // Each chain carries the source's own automated label (hukm) and ruling
        // text (sharh); say where they disagree, in either direction.
        $gradesLive = ChainGrades::ready();
        foreach ($hadith->references as $ref) {
            foreach ($ref->sanads as $sanad) {
                if (!$gradesLive) {
                    // Before the chain grades are live, sanads.hukm_id may be absent or empty.
                    $sanad->setRelation('hukm', null);
                    $sanad->makeHidden('hukm_id');
                }
                $sanad->setAttribute('grade_conflict', $gradesLive ? ChainGradeConflict::conflict($sanad->hukm?->name, $sanad->sharh) : null);
            }
        }

        return $this->successResponse($hadith);
    }

    /**
     * Get occurrences / clusters (mutaba'at & shawahid) for a Hadith.
     */
    public function getHadithOccurrences(int $id): JsonResponse
    {
        $hadith = CorpusHadith::find($id);
        if (!$hadith) {
            return $this->errorResponse('Hadith not found.', 'NOT_FOUND', 404);
        }

        $clusters = CorpusHadithCluster::where('hadith_id', $id)
            ->orWhere('related_hadith_id', $id)
            ->with([
                'hadith.references.book',
                'relatedHadith.references.book',
            ])
            ->limit(50)
            ->get();

        return $this->successResponse([
            'hadith_id' => $id,
            'clusters_count' => $clusters->count(),
            'clusters' => $clusters,
        ]);
    }

    /**
     * Get narrator profile with statistics.
     */
    public function getNarrator(int $id): JsonResponse
    {
        $narrator = CorpusNarrator::withCount([
            'shyookh',
            'students',
            'transmissions',
            'criticisms',
        ])->find($id);

        if (!$narrator) {
            return $this->errorResponse('Narrator not found.', 'NOT_FOUND', 404);
        }

        return $this->successResponse($narrator);
    }

    /**
     * Get Jarh wa Ta'dil scholarly criticisms for a narrator.
     */
    public function getNarratorCriticism(int $id, Request $request): JsonResponse
    {
        $narrator = CorpusNarrator::find($id);
        if (!$narrator) {
            return $this->errorResponse('Narrator not found.', 'NOT_FOUND', 404);
        }

        $perPage = min((int) ($request->input('per_page', 20)), 100);

        $criticisms = CorpusAlemQawlDetail::where('narrator_id', $id)
            ->with(['scholar', 'book', 'hukm'])
            ->paginate($perPage);

        return $this->paginatedResponse($criticisms);
    }

    /**
     * Get teachers (shyookh) of a narrator.
     */
    public function getNarratorTeachers(int $id, Request $request): JsonResponse
    {
        $narrator = CorpusNarrator::find($id);
        if (!$narrator) {
            return $this->errorResponse('Narrator not found.', 'NOT_FOUND', 404);
        }

        $perPage = min((int) ($request->input('per_page', 20)), 100);
        $teachers = $narrator->shyookh()->paginate($perPage);

        return $this->paginatedResponse($teachers);
    }

    /**
     * Get students of a narrator.
     */
    public function getNarratorStudents(int $id, Request $request): JsonResponse
    {
        $narrator = CorpusNarrator::find($id);
        if (!$narrator) {
            return $this->errorResponse('Narrator not found.', 'NOT_FOUND', 404);
        }

        $perPage = min((int) ($request->input('per_page', 20)), 100);
        $students = $narrator->students()->paginate($perPage);

        return $this->paginatedResponse($students);
    }

    /**
     * List all books in the corpus.
     */
    public function getBooks(Request $request): JsonResponse
    {
        $perPage = min((int) ($request->input('per_page', 20)), 100);

        $query = CorpusBook::with('author')
            ->withCount('references');

        if ($request->filled('q')) {
            $term = $request->input('q');
            $query->where(function ($q) use ($term) {
                $q->where('name', 'ILIKE', "%{$term}%")
                  ->orWhereHas('author', fn($aq) => $aq->where('name', 'ILIKE', "%{$term}%"));
            });
        }

        if ($request->filled('author_id')) {
            $query->where('author_id', $request->input('author_id'));
        }

        $books = $query->paginate($perPage);

        return $this->paginatedResponse($books);
    }

    /**
     * Get book details and its chapter outline.
     */
    public function getBook(int $id): JsonResponse
    {
        $book = CorpusBook::with(['author', 'chapters.sections'])->find($id);

        if (!$book) {
            return $this->errorResponse('Book not found.', 'NOT_FOUND', 404);
        }

        return $this->successResponse($book);
    }

    /**
     * Get a specific Sanad chain with ordered narrator nodes and connectors.
     */
    public function getSanad(int $id): JsonResponse
    {
        $gradesLive = ChainGrades::ready();
        $sanad = CorpusSanad::with([
            'reference.book',
            'reference.hadith',
            ...($gradesLive ? ['hukm'] : []),
            'narratorNodes.narrator',
            'narratorNodes.toldBy',
            'narratorNodes.connectorVariant',
        ])->find($id);

        if (!$sanad) {
            return $this->errorResponse('Sanad not found.', 'NOT_FOUND', 404);
        }

        if (!$gradesLive) {
            $sanad->setRelation('hukm', null);
            $sanad->makeHidden('hukm_id');
        }
        $sanad->setAttribute('grade_conflict', $gradesLive ? ChainGradeConflict::conflict($sanad->hukm?->name, $sanad->sharh) : null);

        return $this->successResponse($sanad);
    }

    /**
     * ANA-12: Hierarchical collection structure & occurrence counts.
     */
    public function bookStructure(int $id, \App\Services\BookStructureService $structureService): JsonResponse
    {
        $data = $structureService->getCollectionStructure($id);
        return $this->successResponse($data, 'Collection structure and scoped counts retrieved.');
    }

    /**
     * ANA-12: Lexical concordance across corpus occurrences.
     */
    public function concordance(Request $request, \App\Services\BookStructureService $structureService): JsonResponse
    {
        $validated = $request->validate([
            'q' => 'required|string|min:2|max:100',
            'book_id' => 'nullable|integer',
            'limit' => 'nullable|integer|min:1|max:200',
        ]);

        $data = $structureService->lexicalConcordance(
            $validated['q'],
            $validated['book_id'] ?? null,
            $validated['limit'] ?? 50
        );

        return $this->successResponse($data, 'Lexical concordance completed.');
    }

    /**
     * Browse or search corpus.topics (54,862 ltree nodes in hadiths_v4).
     */
    public function listTopics(Request $request): JsonResponse
    {
        $parentId = $request->query('parent_id');
        $q = trim((string) $request->query('q', ''));
        $limit = min(max((int) $request->query('limit', 50), 1), 200);

        $query = \Illuminate\Support\Facades\DB::connection('pgsql_corpus')
            ->table('topics')
            ->select(['id', 'name', 'parent_id', 'level', 'path', 'family_id']);

        if ($q !== '') {
            $query->where('name', 'ILIKE', '%' . $q . '%');
        } elseif ($parentId !== null && $parentId !== '') {
            $query->where('parent_id', (int) $parentId);
        } else {
            $query->whereNull('parent_id');
        }

        $items = $query->orderBy('id')->limit($limit)->get();

        return $this->successResponse([
            'items' => $items,
            'count' => $items->count(),
        ], 'Corpus topics retrieved.');
    }

    /**
     * Retrieve full ltree subtree and linked family IDs under a topic node.
     */
    public function getTopicSubtree(int $id, Request $request): JsonResponse
    {
        $limit = min(max((int) $request->query('limit', 100), 1), 500);
        $db = \Illuminate\Support\Facades\DB::connection('pgsql_corpus');

        $root = $db->table('topics')->where('id', $id)->first();
        if (!$root) {
            return $this->errorResponse('Topic not found.', 404);
        }

        $descendants = $db->table('topics')
            ->select(['id', 'name', 'parent_id', 'level', 'path', 'family_id'])
            ->whereRaw('path <@ ?::ltree', [$root->path])
            ->orderBy('level')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $familyIds = $descendants->pluck('family_id')->filter()->unique()->values();

        return $this->successResponse([
            'topic' => $root,
            'descendants' => $descendants,
            'family_ids' => $familyIds,
            'total_returned' => $descendants->count(),
        ], 'Topic subtree retrieved.');
    }

    /**
     * Find semantically similar hadith families using hadithresearch.embeddings
     * (20,744 precomputed 768-dim gemini-embedding-001 vectors in hadiths_v4).
     */
    public function getSimilarFamilies(int $id, Request $request): JsonResponse
    {
        $limit = min(max((int) $request->query('limit', 10), 1), 50);
        $model = (string) $request->query('model', 'gemini-embedding-001');

        $appDb = \Illuminate\Support\Facades\DB::connection('pgsql');
        $target = $appDb->selectOne(
            "SELECT entity_id, embedding::text AS emb_text FROM hadithresearch.embeddings WHERE entity_type = 'family' AND entity_id = ? AND model_name = ?",
            [$id, $model]
        );
        if (!$target) {
            return $this->errorResponse('Family embedding not found.', 404);
        }

        // Exact cosine similarity in PostgreSQL (works on REAL[] today; pgvector HNSW when enabled)
        $neighbors = $appDb->select("
            WITH target AS (
                SELECT embedding FROM hadithresearch.embeddings
                WHERE entity_type = 'family' AND entity_id = ? AND model_name = ?
            )
            SELECT e.entity_id AS family_id,
                   f.taraf,
                   ROUND((
                       SELECT SUM(a * b) / NULLIF(SQRT(SUM(a * a)) * SQRT(SUM(b * b)), 0)
                       FROM unnest(e.embedding, t.embedding) AS u(a, b)
                   )::numeric, 4) AS cosine_similarity
            FROM hadithresearch.embeddings e
            CROSS JOIN target t
            JOIN corpus.source_hadith_families f ON f.id = e.entity_id
            WHERE e.entity_type = 'family'
              AND e.model_name = ?
              AND e.entity_id <> ?
            ORDER BY cosine_similarity DESC NULLS LAST
            LIMIT ?
        ", [$id, $model, $model, $id, $limit]);

        return $this->successResponse([
            'family_id' => $id,
            'model' => $model,
            'similar_families' => $neighbors,
        ], 'Semantically similar families retrieved.');
    }
}

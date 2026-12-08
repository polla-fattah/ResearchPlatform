<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Whether the corpus's per-chain grades (sanads.hukm_id) and normalized matn
 * search column (hadiths.matn_search_norm) are live.
 *
 * openhadith's scripts/apply-chain-grades.mjs writes a row to
 * chain_grade_migration in the same transaction that fills sanads.hukm_id and
 * corrects the grade names. Before that row exists the column may be missing,
 * or present but empty, so nothing here may read it.
 */
final class ChainGrades
{
    public const MARKER = 'chain-grades-20261205';

    private const KEY = 'chain_grades_ready';
    private const NORM_KEY = 'corpus_has_matn_search_norm';

    /**
     * Looked up once per HTTP request (cached on the request, so long-lived
     * workers see changes). In console runs (queue workers, scheduled saved
     * queries) the request object lives for the whole process, so nothing is
     * cached there and every call looks again.
     */
    public static function ready(): bool
    {
        $cache = !app()->runningInConsole();
        $attrs = request()->attributes;
        if ($cache && $attrs->has(self::KEY)) {
            return (bool) $attrs->get(self::KEY);
        }
        $conn = DB::connection('pgsql_corpus');
        $table = $conn->selectOne("SELECT to_regclass('chain_grade_migration')::text AS t");
        $ready = $table && $table->t !== null
            && $conn->table('chain_grade_migration')->where('name', self::MARKER)->exists();
        if ($cache) {
            $attrs->set(self::KEY, $ready);
        }
        return $ready;
    }

    /** Whether hadiths.matn_search_norm (Stage S1 of hadiths_v3) exists on the active corpus DB. */
    public static function hasMatnSearchNorm(): bool
    {
        $cache = !app()->runningInConsole();
        $attrs = request()->attributes;
        if ($cache && $attrs->has(self::NORM_KEY)) {
            return (bool) $attrs->get(self::NORM_KEY);
        }
        $conn = DB::connection('pgsql_corpus');
        $exists = $conn->selectOne(
            "SELECT 1 AS ok FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'hadiths' AND column_name = 'matn_search_norm'"
        ) !== null;
        if ($cache) {
            $attrs->set(self::NORM_KEY, $exists);
        }
        return $exists;
    }

    /** Normalize an Arabic search query to match matn_search_norm / arabic_matn_normalize(). */
    public static function normalizeSearchQuery(string $text): string
    {
        $t = class_exists(\Normalizer::class) ? (\Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text) : $text;
        $t = preg_replace('/[\x{064B}-\x{0670}\x{065F}\x{06D6}-\x{06ED}\x{0640}]/u', '', $t);
        $t = preg_replace('/[\x{0622}\x{0623}\x{0625}\x{0671}]/u', 'ا', $t);
        $t = str_replace(['ى', 'ة', 'ؤ', 'ئ'], ['ي', 'ه', 'و', 'ي'], $t);
        $t = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $t);
        $t = preg_replace('/\s+/u', ' ', $t);
        return mb_strtolower(trim($t));
    }
}

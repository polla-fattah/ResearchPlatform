<?php

namespace Tests\Unit;

use App\Models\Corpus\CorpusHadithReference;
use App\Support\ChainGradeConflict as C;
use PHPUnit\Framework\TestCase;

class ChainGradeConflictTest extends TestCase
{
    public function test_ruling_tiers_follow_the_templates(): void
    {
        $this->assertSame(1, C::rulingTier('إسناده متصل ، رجاله ثقات'));
        $this->assertSame(1, C::rulingTier('إِسْنَادُهُ مُتَّصِلٌ'));
        $this->assertSame(2, C::rulingTier('إسناد حسن'));
        $this->assertSame(3, C::rulingTier('إسناده ضعيف ويحسن إذا توبع'));
        $this->assertSame(4, C::rulingTier('إسناد شديد الضعف فيه راو مجهول'));
        $this->assertSame(5, C::rulingTier('إسناد فيه نوح بن أبي مريم القرشي وهو كذاب'));
        $this->assertSame(4, C::rulingTier('إسناده ضعيف جداً'));
        $this->assertSame(4, C::rulingTier('إسناده شديد الضعف'));
        $this->assertSame(5, C::rulingTier('إسناده موضوع'));
        $this->assertSame(1, C::rulingTier('إسناده صحيح'));
        $this->assertNull(C::rulingTier('رجاله ثقات'));
    }

    public function test_conflicts_are_reported_in_both_directions(): void
    {
        $this->assertSame('label_more_generous', C::conflict('Hasan', 'إسناده ضعيف ويحسن إذا توبع'));
        $this->assertSame('label_harsher', C::conflict('ShadeedElDa3f', 'إسناد ضعيف لأن به موضع انقطاع'));
        $this->assertNull(C::conflict('Sa7ee7', 'إسناده متصل ، رجاله ثقات'));
        $this->assertSame('label_kind_differs', C::conflict('Motaham', 'إسناد موضوع لأن به موضع إرسال'));
        $this->assertSame('label_kind_differs', C::conflict('Mawdoo3', 'إسناد فيه فلان وهو متهم بالكذب'));
        $this->assertNull(C::conflict('Mawdoo3', 'إسناد موضوع لأن به موضع إرسال'));
        $this->assertNull(C::conflict('Motaham', 'إسناد فيه فلان وهو متهم بالكذب'));
        $this->assertSame('ruling_unrecognised', C::conflict('Hasan', 'رجاله ثقات'));
        $this->assertFalse(C::supported('Hasan', 'إسناده ضعيف ويحسن إذا توبع'));
        $this->assertTrue(C::supported('ShadeedElDa3f', 'إسناد ضعيف'));
    }

    /**
     * The reference-level grade holds one chain's grade for a whole reference.
     * It must not be reachable from the corpus models: no relation, and the
     * column is hidden from JSON. Grades come from sanads.hukm_id only.
     */
    public function test_reference_level_grade_is_not_reachable(): void
    {
        $this->assertFalse(method_exists(CorpusHadithReference::class, 'hukm'));
        $this->assertContains('hukm_id', (new CorpusHadithReference())->getHidden());
    }
}

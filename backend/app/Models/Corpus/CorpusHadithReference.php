<?php

namespace App\Models\Corpus;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CorpusHadithReference extends CorpusModel
{
    protected $table = 'hadith_references';

    /**
     * hadith_references.hukm_id holds one chain's automated grade for the whole
     * reference (and is NULL once openhadith's apply-chain-grades has run; the
     * old values are in legacy_reference_grades). Never serve it: each chain's
     * own grade is CorpusSanad::hukm().
     */
    protected $hidden = ['hukm_id'];

    public function hadith(): BelongsTo
    {
        return $this->belongsTo(CorpusHadith::class, 'hadith_id');
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(CorpusBook::class, 'book_id');
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(CorpusChapter::class, 'chapter_id');
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(CorpusSection::class, 'section_id');
    }

    public function sanads(): HasMany
    {
        return $this->hasMany(CorpusSanad::class, 'reference_id');
    }
}

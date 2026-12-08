<?php

namespace App\Models\Corpus;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CorpusSanad extends CorpusModel
{
    protected $table = 'sanads';

    public function reference(): BelongsTo
    {
        return $this->belongsTo(CorpusHadithReference::class, 'reference_id');
    }

    /**
     * The chain's own automated grade (sanads.hukm_id, added by the openhadith
     * backend's scripts/apply-chain-grades.mjs). Null where the column is not
     * there yet or the chain has no grade.
     */
    public function hukm(): BelongsTo
    {
        return $this->belongsTo(CorpusHukm::class, 'hukm_id');
    }

    public function narratorNodes(): HasMany
    {
        return $this->hasMany(CorpusHadithHasNarrator::class, 'sanad_id')->orderBy('id');
    }
}

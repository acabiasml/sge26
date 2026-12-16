<?php

namespace App\Models;

use App\Models\Concerns\ImmutableRegistryRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SchoolArchiveVersion extends Model
{
    use ImmutableRegistryRecord;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    public function document(): BelongsTo
    {
        return $this->belongsTo(SchoolArchiveDocument::class);
    }
}

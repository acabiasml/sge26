<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AcademicYearApprovalDocument extends Model
{
    protected $fillable = ['uploaded_by_user_id', 'name', 'path', 'sha256'];
}

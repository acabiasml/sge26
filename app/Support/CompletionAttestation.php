<?php

namespace App\Support;

use App\Models\AcademicCourse;
use App\Models\Person;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class CompletionAttestation
{
    public const TYPE = 'student-completion-attestation';

    public const TITLE = 'Atestado de conclusão';

    public const STAGES = [
        AcademicCourse::STAGE_ELEMENTARY => AcademicCourse::STAGE_LABELS[AcademicCourse::STAGE_ELEMENTARY],
        AcademicCourse::STAGE_HIGH_SCHOOL => AcademicCourse::STAGE_LABELS[AcademicCourse::STAGE_HIGH_SCHOOL],
    ];

    /** @return Builder<Person> */
    public static function people(User $user): Builder
    {
        $people = Person::query();
        if ($user->isAdministrator()) {
            return $people;
        }

        $schools = $user->manageableSchoolIds();

        return $people->where(fn (Builder $query) => $query->inSchoolRecords($schools)
            ->orWhereHas('studentEnrollments.schoolClass.academicYear', fn (Builder $year) => $year->whereIn('school_id', $schools))
            ->orWhereHas('academicHistories', fn (Builder $history) => $history->whereIn('school_id', $schools)));
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $years = DB::table('academic_years')
                ->where('reference_year', 2027)
                ->whereIn('school_id', DB::table('schools')->select('id')->where('name', 'Lar São Domingos Sávio'))
                ->lockForUpdate()
                ->pluck('school_id', 'id');

            $days = DB::table('calendar_days')
                ->whereIn('academic_year_id', $years->keys())
                ->where('type', 'outro')
                ->lockForUpdate()
                ->get(['id', 'academic_year_id', 'title', 'description']);

            foreach ($days as $day) {
                $label = Str::lower(Str::ascii($day->title.' '.$day->description));
                if (! preg_match('/\breuni(?:ao|oes)\s+(?:bimestra(?:l|is)\s+)?(?:com\s+(?:(?:os|as)\s+)?|d(?:e|os|as)\s+|entre\s+)?(?:pais|responsaveis|familias)\b/', $label)
                    || preg_match('/\b(?:cancelad\w*|suspens\w*|adiad\w*|planejamento|preparacao)\b/', $label)) {
                    continue;
                }

                DB::table('calendar_days')->where('id', $day->id)->update([
                    'type' => 'reuniao_pais',
                    'updated_at' => now(),
                ]);

                DB::table('audit_logs')->insert([
                    'school_id' => $years[$day->academic_year_id],
                    'auditable_type' => 'App\\Models\\CalendarDay',
                    'auditable_id' => $day->id,
                    'action' => 'updated',
                    'old_values' => json_encode(['type' => 'outro'], JSON_THROW_ON_ERROR),
                    'new_values' => json_encode(['type' => 'reuniao_pais'], JSON_THROW_ON_ERROR),
                    'metadata' => json_encode(['migration' => 'classify_parent_meetings_in_lar_2027_calendar'], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        // Preserva a classificação e as edições posteriores feitas pela escola.
    }
};

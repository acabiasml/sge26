<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CalendarDay extends Model
{
    use Auditable;

    public const TYPE_SCHOOL_DAY = 'letivo';

    public const TYPE_HOLIDAY = 'feriado';

    public const TYPE_FINAL_VACATION = 'ferias_finais';

    public const TYPE_RECESS = 'recesso';

    public const TYPE_WEEKEND = 'fim_de_semana';

    public const TYPE_TRAINING = 'formacao';

    public const TYPE_CLASS_COUNCIL = 'conselho_classe';

    public const TYPE_PARENT_MEETING = 'reuniao_pais';

    public const TYPE_MEMORY = 'memoria';

    public const TYPE_OTHER = 'outro';

    public const TYPE_LABELS = [
        self::TYPE_SCHOOL_DAY => 'Letivo',
        self::TYPE_HOLIDAY => 'Feriado',
        self::TYPE_FINAL_VACATION => 'Férias',
        self::TYPE_RECESS => 'Recesso escolar',
        self::TYPE_WEEKEND => 'Fim de semana',
        self::TYPE_TRAINING => 'Estudos pedagógicos',
        self::TYPE_CLASS_COUNCIL => 'Conselho de classe',
        self::TYPE_PARENT_MEETING => 'Reunião de pais e mestres',
        self::TYPE_MEMORY => 'Memória',
        self::TYPE_OTHER => 'Outro',
    ];

    public const PRINT_CODES = [
        self::TYPE_SCHOOL_DAY => '*',
        self::TYPE_HOLIDAY => 'F',
        self::TYPE_FINAL_VACATION => 'FF',
        self::TYPE_RECESS => 'RE',
        self::TYPE_WEEKEND => '',
        self::TYPE_TRAINING => 'EP',
        self::TYPE_CLASS_COUNCIL => 'CC',
        self::TYPE_PARENT_MEETING => 'RP',
        self::TYPE_MEMORY => 'M',
        self::TYPE_OTHER => 'O',
    ];

    protected $fillable = [
        'academic_year_id',
        'date',
        'type',
        'counts_as_school_day',
        'title',
        'description',
        'manually_configured',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'counts_as_school_day' => 'boolean',
            'manually_configured' => 'boolean',
        ];
    }

    /** @param list<string> $periodNames */
    public function isCustom(array $periodNames): bool
    {
        if ($this->manually_configured || filled($this->description)
            || $this->counts_as_school_day !== ($this->type === self::TYPE_SCHOOL_DAY)) {
            return true;
        }

        // Os calendários importados podem usar o nome do período nos dias letivos automáticos.
        return match ($this->type) {
            self::TYPE_SCHOOL_DAY => filled($this->title) && ! in_array($this->title, $periodNames, true),
            self::TYPE_WEEKEND => filled($this->title) && $this->title !== 'Fim de semana',
            self::TYPE_FINAL_VACATION => filled($this->title) && $this->title !== 'Férias',
            self::TYPE_RECESS => filled($this->title) && $this->title !== 'Recesso escolar',
            default => true,
        };
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function label(): string
    {
        return self::TYPE_LABELS[$this->type] ?? $this->type;
    }

    public function printCode(): string
    {
        $code = $this->eventCode();

        if ($code === '' && $this->date?->isSaturday()) {
            $code = 'S';
        }

        return $code.($this->counts_as_school_day ? '*' : '');
    }

    public function eventCode(): string
    {
        return $this->type === self::TYPE_SCHOOL_DAY ? '' : (self::PRINT_CODES[$this->type] ?? self::PRINT_CODES[self::TYPE_OTHER]);
    }

    /**
     * @param  iterable<string>  $codes
     * @return array<string, string>
     */
    public static function printLegend(iterable $codes): array
    {
        $usedCodes = [];
        foreach ($codes as $code) {
            $usedCodes[$code] = true;
            if ($code !== '*' && str_ends_with($code, '*')) {
                $usedCodes['*'] = true;
                $usedCodes[rtrim($code, '*')] = true;
            }
        }

        return array_intersect_key([
            '*' => 'Dia letivo',
            'S' => 'Sábado',
            'D' => 'Domingo',
            'F' => 'Feriado',
            'FF' => 'Férias',
            self::PRINT_CODES[self::TYPE_RECESS] => self::TYPE_LABELS[self::TYPE_RECESS],
            'EP' => 'Estudos pedagógicos',
            'CC' => 'Conselho de classe',
            self::PRINT_CODES[self::TYPE_PARENT_MEETING] => self::TYPE_LABELS[self::TYPE_PARENT_MEETING],
            'IP' => 'Início de período avaliativo',
            'TP' => 'Término de período avaliativo',
            'M' => 'Memória institucional',
            'O' => 'Outro',
            '' => 'Sem marcação',
        ], $usedCodes);
    }

    public static function labelWithPrintCode(string $type): string
    {
        $label = __(self::TYPE_LABELS[$type] ?? $type);
        $code = self::PRINT_CODES[$type] ?? null;

        return filled($code) ? "{$label} ({$code})" : $label.' ('.__('S/D').')';
    }
}

<?php

namespace App\Models;

use Database\Factories\VisitScheduleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Trip (SPD) of a salesman.
 *
 * @property int $id
 * @property int $sales_id
 * @property string $period_start
 * @property string|null $period_end
 */
class VisitSchedule extends Model
{
    /** @use HasFactory<VisitScheduleFactory> */
    use HasFactory;

    protected $table = 'sales_visit_schedules';

    protected $guarded = ['id'];

    /** @return BelongsTo<Sales, $this> */
    public function sales(): BelongsTo
    {
        return $this->belongsTo(Sales::class, 'sales_id');
    }

    /** @return HasMany<CategoryBk, $this> */
    public function categoryBk(): HasMany
    {
        return $this->hasMany(CategoryBk::class, 'sales_visit_schedule_id');
    }
}

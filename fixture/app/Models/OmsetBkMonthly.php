<?php

namespace App\Models;

use Database\Factories\OmsetBkMonthlyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Monthly target/achievement (sales_visit_schedule_id 0 = the month row).
 *
 * @property int $id
 * @property int $sales_id
 * @property int $sales_visit_schedule_id
 * @property string $period_start
 * @property string $total_target_nominal
 * @property string $total_achievement_nominal
 * @property int $total_target_qty
 * @property int $total_achievement_qty
 */
class OmsetBkMonthly extends Model
{
    /** @use HasFactory<OmsetBkMonthlyFactory> */
    use HasFactory;

    protected $table = 'achievement_omset_bk_monthlies';

    protected $guarded = ['id'];

    /** @return BelongsTo<Sales, $this> */
    public function sales(): BelongsTo
    {
        return $this->belongsTo(Sales::class, 'sales_id');
    }
}

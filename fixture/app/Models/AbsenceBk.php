<?php

namespace App\Models;

use Database\Factories\AbsenceBkFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Daily accommodation BK (BK akomodasi).
 *
 * @property int $id
 * @property int $sales_id
 * @property string $tanggal
 * @property string $nominal_bk
 * @property string|null $paid_at
 */
class AbsenceBk extends Model
{
    /** @use HasFactory<AbsenceBkFactory> */
    use HasFactory;

    protected $table = 'achievement_absence_bk_monthlies';

    protected $guarded = ['id'];

    /** @return BelongsTo<Sales, $this> */
    public function sales(): BelongsTo
    {
        return $this->belongsTo(Sales::class, 'sales_id');
    }
}

<?php

namespace App\Models;

use Database\Factories\CategoryBkFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * BK earned per rule (and per trip, product group, customer).
 *
 * @property int $id
 * @property int $sales_id
 * @property int|null $sales_visit_schedule_id
 * @property int $ketentuan_name_id
 * @property string|null $kelompok_produk
 * @property string|null $customer_name
 * @property string $tanggal
 * @property string $nominal_bk
 * @property bool $approved
 */
class CategoryBk extends Model
{
    /** @use HasFactory<CategoryBkFactory> */
    use HasFactory;

    protected $table = 'achievement_category_bks';

    protected $guarded = ['id'];

    /** @return BelongsTo<Sales, $this> */
    public function sales(): BelongsTo
    {
        return $this->belongsTo(Sales::class, 'sales_id');
    }

    /** @return BelongsTo<KetentuanBkName, $this> */
    public function ketentuanName(): BelongsTo
    {
        return $this->belongsTo(KetentuanBkName::class, 'ketentuan_name_id');
    }

    /** @return BelongsTo<VisitSchedule, $this> */
    public function visitSchedule(): BelongsTo
    {
        return $this->belongsTo(VisitSchedule::class, 'sales_visit_schedule_id');
    }
}

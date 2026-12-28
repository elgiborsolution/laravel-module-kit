<?php

namespace App\Models;

use Database\Factories\SalesFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Salesman master (source model of the summary-bk report fixture; the kit never migrates or changes it).
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $name
 * @property string|null $mobile_no
 * @property int $type
 * @property string $status_txt
 * @property int|null $divisi_biaya_id
 * @property string|null $bank_account_no
 * @property string|null $bank_name
 */
class Sales extends Model
{
    /** @use HasFactory<SalesFactory> */
    use HasFactory;

    protected $table = 'sales';

    protected $guarded = ['id'];

    /** @return HasMany<SalesMeta, $this> */
    public function metas(): HasMany
    {
        return $this->hasMany(SalesMeta::class, 'sales_id');
    }

    /** @return HasMany<AbsenceBk, $this> */
    public function absenceBk(): HasMany
    {
        return $this->hasMany(AbsenceBk::class, 'sales_id');
    }

    /** @return HasMany<AbsenceBk, $this> paid rows only: a constrained relation (reports must honour its where) */
    public function absenceBkPaid(): HasMany
    {
        return $this->hasMany(AbsenceBk::class, 'sales_id')->whereNotNull('paid_at');
    }

    /** @return HasMany<CategoryBk, $this> approved rows only (constrained relation) */
    public function categoryBkApproved(): HasMany
    {
        return $this->hasMany(CategoryBk::class, 'sales_id')->where('approved', true);
    }

    /** @return HasMany<OmsetBkMonthly, $this> */
    public function omsetMonthly(): HasMany
    {
        return $this->hasMany(OmsetBkMonthly::class, 'sales_id');
    }

    /** @return HasMany<CategoryBk, $this> */
    public function categoryBk(): HasMany
    {
        return $this->hasMany(CategoryBk::class, 'sales_id');
    }

    /** @return HasMany<VisitSchedule, $this> */
    public function visitSchedules(): HasMany
    {
        return $this->hasMany(VisitSchedule::class, 'sales_id');
    }

    /** @return HasOne<ExitClearance, $this> */
    public function exitClearance(): HasOne
    {
        return $this->hasOne(ExitClearance::class, 'sales_id');
    }

    /** @return BelongsTo<DivisiPenjualan, $this> */
    public function divisiBiaya(): BelongsTo
    {
        return $this->belongsTo(DivisiPenjualan::class, 'divisi_biaya_id');
    }
}

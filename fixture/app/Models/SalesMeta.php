<?php

namespace App\Models;

use Database\Factories\SalesMetaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Employment history rows; the newest row holds the current NIP.
 *
 * @property int $id
 * @property int $sales_id
 * @property string $nip
 */
class SalesMeta extends Model
{
    /** @use HasFactory<SalesMetaFactory> */
    use HasFactory;

    protected $table = 'sales_metas';

    protected $guarded = ['id'];

    /** @return BelongsTo<Sales, $this> */
    public function sales(): BelongsTo
    {
        return $this->belongsTo(Sales::class, 'sales_id');
    }
}

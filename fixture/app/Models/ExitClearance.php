<?php

namespace App\Models;

use Database\Factories\ExitClearanceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Resignation of a salesman.
 *
 * @property int $id
 * @property int $sales_id
 * @property string $resigned_at
 */
class ExitClearance extends Model
{
    /** @use HasFactory<ExitClearanceFactory> */
    use HasFactory;

    protected $table = 'sales_exit_clearances';

    protected $guarded = ['id'];

    /** @return BelongsTo<Sales, $this> */
    public function sales(): BelongsTo
    {
        return $this->belongsTo(Sales::class, 'sales_id');
    }
}

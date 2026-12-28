<?php

namespace App\Models;

use Database\Factories\KetentuanBkNameFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * BK rule names: type 1 per product group per store, type 2 per month.
 *
 * @property int $id
 * @property string $name
 * @property int $type
 */
class KetentuanBkName extends Model
{
    /** @use HasFactory<KetentuanBkNameFactory> */
    use HasFactory;

    protected $table = 'ketentuan_bk_names';

    protected $guarded = ['id'];

}

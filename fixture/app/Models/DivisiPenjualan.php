<?php

namespace App\Models;

use Database\Factories\DivisiPenjualanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Cost division (lookup).
 *
 * @property int $id
 * @property string $code
 * @property string $name
 */
class DivisiPenjualan extends Model
{
    /** @use HasFactory<DivisiPenjualanFactory> */
    use HasFactory;

    protected $table = 'divisi_penjualans';

    protected $guarded = ['id'];

}

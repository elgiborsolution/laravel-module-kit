<?php

namespace App\Models;

use Database\Factories\BranchFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Dependent lookup target of the fixture specs (belongs to a company).
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $company_id
 * @property string $name
 */
class Branch extends Model
{
    /** @use HasFactory<BranchFactory> */
    use HasFactory;

    protected $fillable = ['tenant_id', 'company_id', 'name'];
}

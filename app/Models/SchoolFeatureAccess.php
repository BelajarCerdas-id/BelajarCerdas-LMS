<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SchoolFeatureAccess extends Model
{
    use HasFactory;

    public const ALL_ROLES = '*';

    protected $table = 'school_feature_access';

    protected $fillable = [
        'school_partner_id',
        'feature_key',
        'role',
        'enabled',
        'updated_by',
    ];

    protected $casts = [
        'enabled' => 'boolean',
    ];

    public function SchoolPartner()
    {
        return $this->belongsTo(SchoolPartner::class, 'school_partner_id');
    }

    public function UpdatedBy()
    {
        return $this->belongsTo(UserAccount::class, 'updated_by');
    }
}

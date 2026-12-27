<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Country extends Model
{
    use HasFactory;
    
    protected $fillable = ['name','iso_code','flag','currency','is_active'];

    public function cities()
    {
        return $this->hasMany(City::class);
    }
}

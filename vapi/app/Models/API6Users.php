<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class API6Users extends Model
{
    use HasFactory;

    public $timestamps = false;
    // Mass assignment fix: 'credit' removed so clients cannot set it via create()/update().
    protected $fillable=['name','username','password'];
    protected $hidden=['password'];
}

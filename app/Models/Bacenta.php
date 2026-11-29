<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Bacenta extends Model
{
    use HasFactory;
    use SoftDeletes;
    protected $guarded = ['id'];

    /**
     * Members and services keep denormalized copies of their bacenta's
     * region / zone / stream for role-scoped reads. Re-stamp them after the
     * bacenta moves so leads' lists stay accurate.
     */
    public function syncHierarchyCopies(): void
    {
        $hierarchy = [
            'region_id' => $this->region_id,
            'zone_id' => $this->zone_id,
            'stream_id' => Region::find($this->region_id)?->stream_id,
        ];
        Member::where('bacenta_id', $this->id)->update($hierarchy);
        Service::where('bacenta_id', $this->id)->update($hierarchy);
    }

    public function zone(){
        return $this->belongsTo(Zone::class);
    }

    public function leader(){
        return $this->belongsTo(User::class, 'leader_id');
    }

    public function members(){
        return $this->hasMany(Member::class);
    }

    public function region() {
        return $this->belongsTo(Region::class, 'region_id', 'id');
    }

    public function location() {
        return $this->belongsTo(Location::class);
    }

    public function services(){
        return $this->hasMany(Service::class, 'bacenta_id', 'id');
    }

    public function busArrivals(){
        return $this->hasMany(Arrival::class, 'bacenta_id', 'id');
    }

}

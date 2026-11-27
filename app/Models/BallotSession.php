<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BallotSession extends Model
{
    protected $table = 'ballot_sessions';
    protected $primaryKey = 'session_id';

    // The table has created_at (filled by the database) but no updated_at
    public $timestamps = false;

    protected $fillable = ['name', 'starts_at', 'ends_at', 'allocated_at', 'random_seed'];

    protected function casts(): array
    {
        return [
            'starts_at'    => 'datetime',
            'ends_at'      => 'datetime',
            'allocated_at' => 'datetime',
            'created_at'   => 'datetime',
        ];
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class, 'session_id', 'session_id');
    }

    // Worked out from the dates, never stored, so it can't go out of date
    public function status(): string
    {
        if ($this->allocated_at !== null) {
            return 'Allocated';
        }

        $now = now();

        if ($now->lt($this->starts_at)) {
            return 'Scheduled';
        }

        return $now->lt($this->ends_at) ? 'Open' : 'Closed';
    }

    // Students may apply or withdraw only while it is open
    public function isOpen(): bool
    {
        return $this->status() === 'Open';
    }
}

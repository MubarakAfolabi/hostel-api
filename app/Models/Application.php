<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Application extends Model
{
    protected $table = 'applications';
    protected $primaryKey = 'application_id';

    // The table has applied_at (filled by the database), not created_at/updated_at
    public $timestamps = false;

    protected $fillable = ['session_id', 'student_id', 'status', 'applied_at', 'decided_at'];

    protected function casts(): array
    {
        return [
            'applied_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(BallotSession::class, 'session_id', 'session_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id', 'student_id');
    }
}

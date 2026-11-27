<?php

namespace App\Models;

class Student extends StringKeyModel
{
    protected $primaryKey = 'student_id';
    protected $fillable = ['student_id', 'user_id', 'first_name', 'last_name', 'gender', 'level', 'department', 'phone'];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'user_id');
    }
    public function bed()
    {
        return $this->hasOne(Bed::class, 'student_id', 'student_id');
    }
    public function applications()
    {
        return $this->hasMany(Application::class, 'student_id', 'student_id');
    }
}

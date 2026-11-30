<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['appointment_id', 'service_id', 'name', 'duration_minutes', 'price'])]
class AppointmentService extends Model
{
    protected $table = 'appointment_service';

    public $timestamps = false;
}

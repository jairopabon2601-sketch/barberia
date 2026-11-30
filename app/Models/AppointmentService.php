<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $appointment_id
 * @property int $service_id
 * @property string $name
 * @property int $duration_minutes
 * @property int $price
 */
#[Fillable(['appointment_id', 'service_id', 'name', 'duration_minutes', 'price'])]
class AppointmentService extends Model
{
    protected $table = 'appointment_service';

    public $timestamps = false;
}

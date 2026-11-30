<?php

namespace App\Exceptions;

use RuntimeException;

/** Una regla de negocio impidió la operación; el mensaje es apto para mostrar al cliente. */
class BookingRuleException extends RuntimeException {}

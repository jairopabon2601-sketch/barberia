<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Transacción para operaciones que bloquean filas (FOR UPDATE) y luego releen
 * datos. Usa READ COMMITTED para que, tras esperar un bloqueo, toda lectura vea
 * lo último confirmado (con REPEATABLE READ MariaDB falla con el error 1020).
 * Si ya hay una transacción abierta (p. ej. en las pruebas) no cambia el nivel.
 */
class Tx
{
    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function run(Closure $callback)
    {
        if (DB::transactionLevel() === 0) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        return DB::transaction($callback);
    }
}

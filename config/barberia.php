<?php

return [
    /*
     | Administrador inicial que crea `php artisan db:seed`. Se crea una sola vez:
     | si el correo ya existe, el seeder NO toca su contraseña. En producción el
     | seeder se niega a correr con la contraseña por defecto.
     */
    'admin' => [
        'name' => env('ADMIN_NAME', 'Administrador'),
        'email' => env('ADMIN_EMAIL', 'admin@barberia.test'),
        'password' => env('ADMIN_PASSWORD', 'cambiar-esta-clave'),
    ],
];

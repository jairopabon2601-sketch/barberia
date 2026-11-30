<?php

use App\Exceptions\BookingRuleException;
use App\Exceptions\SlotUnavailableException;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\ValidateApiSignature;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => EnsureUserHasRole::class,
            'api.signed' => ValidateApiSignature::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Reglas de negocio → JSON claro en la API (409 si la hora ya no está, 422 en el resto)
        $exceptions->render(function (BookingRuleException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => $e->getMessage()], $e instanceof SlotUnavailableException ? 409 : 422);
            }
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

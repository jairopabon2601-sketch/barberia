<?php

use App\Enums\Role;
use App\Models\User;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware(['web', 'auth', 'role:admin'])->get('/_solo-admin', fn () => 'ok');
    Route::middleware(['web', 'auth', 'role:admin,barbero'])->get('/_personal', fn () => 'ok');
});

it('permite al administrador entrar a rutas de admin', function () {
    $this->actingAs(User::factory()->admin()->create())->get('/_solo-admin')->assertOk();
});

it('prohíbe a un barbero las rutas de administrador', function () {
    $this->actingAs(User::factory()->create())->get('/_solo-admin')->assertForbidden();
});

it('permite a admin y barbero las rutas del personal', function () {
    $this->actingAs(User::factory()->admin()->create())->get('/_personal')->assertOk();
    $this->actingAs(User::factory()->create())->get('/_personal')->assertOk();
});

it('bloquea a usuarios inactivos', function () {
    $this->actingAs(User::factory()->admin()->inactive()->create())->get('/_personal')->assertForbidden();
});

it('redirige a invitados al login', function () {
    $this->get('/_personal')->assertRedirect('/login');
});

it('expone el rol como enum y helpers', function () {
    $admin = User::factory()->admin()->create();
    expect($admin->role)->toBe(Role::Admin)->and($admin->isAdmin())->toBeTrue()->and($admin->isBarber())->toBeFalse();
});

it('no ofrece registro público', function () {
    $this->get('/register')->assertNotFound();
});

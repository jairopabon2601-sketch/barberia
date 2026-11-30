<?php

use App\Models\NotificationLog;
use App\Models\User;
use Livewire\Livewire;

beforeEach(fn () => $this->actingAs(User::factory()->admin()->create()));

it('solo el administrador ve los mensajes', function () {
    $this->get(route('admin.messages'))->assertOk()->assertSee('Mensajes a clientes');
    auth()->logout();
    $this->actingAs(User::factory()->create())->get(route('admin.messages'))->assertForbidden();
});

it('lista los mensajes con su estado y filtra por fallidos', function () {
    NotificationLog::create(['type' => 'cita_confirmada', 'channel' => 'log', 'recipient' => '3001111111', 'message' => 'Mensaje bueno', 'status' => 'enviado']);
    NotificationLog::create(['type' => 'cita_confirmada', 'channel' => 'twilio_sms', 'recipient' => '3002222222', 'message' => 'Mensaje malo', 'status' => 'fallido', 'error' => 'Twilio rechazó']);

    Livewire::test('pages::admin.messages')->assertSee('Mensaje bueno')->assertSee('Mensaje malo')->assertSee('Twilio rechazó')
        ->set('filter', 'fallido')->assertDontSee('Mensaje bueno')->assertSee('Mensaje malo');
});

it('permite reintentar un envío fallido', function () {
    $log = NotificationLog::create(['type' => 'cita_confirmada', 'channel' => 'log', 'recipient' => '3002222222', 'message' => 'Reintento', 'status' => 'fallido', 'error' => 'caído']);
    Livewire::test('pages::admin.messages')->call('retry', $log->id);
    $log->refresh();
    expect($log->status)->toBe('enviado')->and($log->error)->toBeNull();
});

<?php

use App\Models\NotificationLog;
use App\Notifications\Notifier;
use App\Notifications\PhoneFormatter;
use Illuminate\Support\Facades\Http;

describe('formato de teléfono', function () {
    it('agrega el indicativo de Colombia a un celular de 10 dígitos', function () {
        expect(PhoneFormatter::e164('300 123 4567'))->toBe('+573001234567')
            ->and(PhoneFormatter::e164('3001234567'))->toBe('+573001234567');
    });

    it('respeta números que ya traen indicativo', function () {
        expect(PhoneFormatter::e164('+57 300 123 4567'))->toBe('+573001234567')
            ->and(PhoneFormatter::e164('573001234567'))->toBe('+573001234567');
    });

    it('usa el indicativo configurado', function () {
        config(['notifications.country_code' => '52']);
        expect(PhoneFormatter::e164('5512345678'))->toBe('+525512345678');
    });

    it('rechaza números imposibles', function (string $n) {
        PhoneFormatter::e164($n);
    })->with(['123', '12345678901234567890'])->throws(InvalidArgumentException::class);
});

describe('Twilio', function () {
    beforeEach(fn () => config([
        'notifications.driver' => 'twilio_sms',
        'notifications.twilio' => ['sid' => 'ACtest', 'token' => 'secreto', 'sms_from' => '+15005550006', 'whatsapp_from' => '+14155238886'],
    ]));

    it('envía SMS con autenticación básica y el cuerpo del mensaje', function () {
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM123'], 201)]);
        $log = app(Notifier::class)->send('prueba', '3001234567', 'Hola mundo');

        Http::assertSent(fn ($r) => $r->url() === 'https://api.twilio.com/2010-04-01/Accounts/ACtest/Messages.json'
            && $r['To'] === '+573001234567' && $r['From'] === '+15005550006' && $r['Body'] === 'Hola mundo'
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('ACtest:secreto')));
        expect($log->fresh()->status)->toBe('enviado')->and($log->fresh()->channel)->toBe('twilio_sms');
    });

    it('envía WhatsApp con el prefijo whatsapp:', function () {
        config(['notifications.driver' => 'twilio_whatsapp']);
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM123'], 201)]);
        app(Notifier::class)->send('prueba', '3001234567', 'Hola');

        Http::assertSent(fn ($r) => $r['To'] === 'whatsapp:+573001234567' && $r['From'] === 'whatsapp:+14155238886');
    });

    it('marca fallido y guarda el motivo si Twilio rechaza el mensaje', function () {
        Http::fake(['api.twilio.com/*' => Http::response(['message' => 'The To number is not a valid phone number'], 400)]);
        try {
            app(Notifier::class)->send('prueba', '3001234567', 'Hola');
        } catch (RuntimeException) {
        }
        $log = NotificationLog::firstOrFail();
        expect($log->status)->toBe('fallido')->and($log->error)->toContain('400')->toContain('not a valid phone number');
    });

    it('falla con un mensaje claro si falta configuración, sin llamar a la red', function () {
        config(['notifications.twilio.token' => null]);
        Http::fake();
        try {
            app(Notifier::class)->send('prueba', '3001234567', 'Hola');
        } catch (RuntimeException) {
        }
        Http::assertNothingSent();
        expect(NotificationLog::firstOrFail()->error)->toContain('TWILIO_TOKEN');
    });
});

describe('WhatsApp Cloud', function () {
    beforeEach(fn () => config([
        'notifications.driver' => 'whatsapp_cloud',
        'notifications.whatsapp_cloud' => ['token' => 'tok', 'phone_id' => '12345', 'version' => 'v20.0'],
    ]));

    it('envía un texto por la API de Meta con el token', function () {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]], 200)]);
        $log = app(Notifier::class)->send('prueba', '300 123 4567', 'Hola');

        Http::assertSent(fn ($r) => $r->url() === 'https://graph.facebook.com/v20.0/12345/messages'
            && $r->hasHeader('Authorization', 'Bearer tok')
            && $r['messaging_product'] === 'whatsapp' && $r['to'] === '573001234567' && $r['type'] === 'text' && $r['text']['body'] === 'Hola');
        expect($log->fresh()->status)->toBe('enviado');
    });

    it('registra el error que devuelve Meta', function () {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Re-engagement message']], 400)]);
        try {
            app(Notifier::class)->send('prueba', '3001234567', 'Hola');
        } catch (RuntimeException) {
        }
        expect(NotificationLog::firstOrFail()->error)->toContain('Re-engagement message');
    });
});

it('la configuración de drivers es serializable (php artisan config:cache)', function () {
    foreach (config('notifications.drivers') as $driver) {
        expect($driver)->toBeString();
    }
    expect(fn () => serialize(config('notifications')))->not->toThrow(Throwable::class);
});

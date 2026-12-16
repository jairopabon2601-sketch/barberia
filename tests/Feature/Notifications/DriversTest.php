<?php

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\NotificationLog;
use App\Models\Service;
use App\Notifications\Notifier;
use App\Notifications\PhoneFormatter;
use App\Services\BookingNotifier;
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

    // Revisión, falla 4: WhatsApp por Twilio mandaba texto libre.
    it('envía WhatsApp con el prefijo whatsapp: y la plantilla aprobada (Content SID)', function () {
        config(['notifications.driver' => 'twilio_whatsapp', 'notifications.templates.prueba' => ['meta' => 'prueba', 'twilio' => 'HX123']]);
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM123'], 201)]);
        app(Notifier::class)->send('prueba', '3001234567', 'Hola Ana', null, ['Ana', 'mañana']);

        Http::assertSent(fn ($r) => $r['To'] === 'whatsapp:+573001234567' && $r['From'] === 'whatsapp:+14155238886'
            && $r['ContentSid'] === 'HX123' && json_decode($r['ContentVariables'], true) === ['1' => 'Ana', '2' => 'mañana']
            && ! isset($r['Body']));
    });

    it('no manda WhatsApp por Twilio sin plantilla y dice cuál falta', function () {
        config(['notifications.driver' => 'twilio_whatsapp', 'notifications.templates.prueba' => ['meta' => 'prueba', 'twilio' => null]]);
        Http::fake();
        try {
            app(Notifier::class)->send('prueba', '3001234567', 'Hola');
        } catch (RuntimeException) {
        }
        Http::assertNothingSent();
        expect(NotificationLog::firstOrFail()->error)->toContain('TWILIO_TPL_PRUEBA');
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
        'notifications.templates.prueba' => ['meta' => 'prueba_tpl', 'twilio' => null],
        'notifications.template_language' => 'es_CO',
    ]));

    // Revisión, falla 4: WhatsApp Cloud mandaba texto libre.
    it('envía la plantilla aprobada por la API de Meta con sus variables', function () {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]], 200)]);
        $log = app(Notifier::class)->send('prueba', '300 123 4567', 'Hola Ana', null, ['Ana', 'mañana 10:00 am']);

        Http::assertSent(fn ($r) => $r->url() === 'https://graph.facebook.com/v20.0/12345/messages'
            && $r->hasHeader('Authorization', 'Bearer tok')
            && $r['messaging_product'] === 'whatsapp' && $r['to'] === '573001234567' && $r['type'] === 'template'
            && ! isset($r['text'])
            && $r['template']['name'] === 'prueba_tpl' && $r['template']['language']['code'] === 'es_CO'
            && $r['template']['components'][0]['type'] === 'body'
            && $r['template']['components'][0]['parameters'] === [['type' => 'text', 'text' => 'Ana'], ['type' => 'text', 'text' => 'mañana 10:00 am']]);
        expect($log->fresh()->status)->toBe('enviado')->and($log->fresh()->template_params)->toBe(['Ana', 'mañana 10:00 am']);
    });

    it('no manda nada sin plantilla configurada y dice cuál falta', function () {
        config(['notifications.templates.prueba.meta' => '']);
        Http::fake();
        try {
            app(Notifier::class)->send('prueba', '3001234567', 'Hola');
        } catch (RuntimeException) {
        }
        Http::assertNothingSent();
        expect(NotificationLog::firstOrFail()->status)->toBe('fallido')->and(NotificationLog::firstOrFail()->error)->toContain('WHATSAPP_TPL_PRUEBA');
    });

    it('la confirmación de cita usa la plantilla cita_confirmada con nombre, hora, servicios y enlace', function () {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]], 200)]);
        $customer = Customer::factory()->create(['name' => 'Ana', 'phone' => '3001234567']);
        $a = Appointment::factory()->at('2026-12-02 10:00')->create(['customer_id' => $customer->id]);
        $corte = Service::factory()->create(['name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);
        $a->services()->create(['service_id' => $corte->id, 'name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);

        app(BookingNotifier::class)->confirmed($a);

        $params = NotificationLog::where('type', 'cita_confirmada')->firstOrFail()->template_params;
        expect($params)->toHaveCount(4)->and($params[0])->toBe('Ana')->and($params[1])->toContain('10:00')
            ->and($params[2])->toBe('Corte')->and($params[3])->toContain('/reserva/'.$a->id);
        Http::assertSent(fn ($r) => $r['template']['name'] === 'cita_confirmada' && count($r['template']['components'][0]['parameters']) === 4);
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
